<?php

declare(strict_types=1);

namespace Plugins\Hospital\Application\Services;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ServiceException;
use Plugins\Hospital\API\Contracts\LabServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Application\Context\WriteStamp;
use Plugins\Hospital\Application\Support\HospitalSettings;
use Plugins\Hospital\Application\Support\Input;
use Plugins\Hospital\Application\Support\UnitOfWork;
use Plugins\Hospital\Domain\Services\ReferenceRange;
use Plugins\Hospital\Domain\Services\ReleaseGate;
use Plugins\Hospital\Domain\ValueObjects\AccessLevel;
use Plugins\Hospital\Domain\ValueObjects\Role;
use Plugins\Hospital\Domain\ValueObjects\Uuid;
use Plugins\Hospital\Domain\ValueObjects\VisitStatus;
use Plugins\Hospital\Application\Support\AuditTrail;
use Plugins\Hospital\Infrastructure\Persistence\BillingRepository;
use Plugins\Hospital\Infrastructure\Persistence\CatalogRepository;
use Plugins\Hospital\Infrastructure\Persistence\OrderRepository;
use Plugins\Hospital\Infrastructure\Persistence\SettingsRepository;
use Plugins\Hospital\Infrastructure\Persistence\VisitRepository;
use Plugins\Hospital\Infrastructure\Printing\DocumentBuilder;

/**
 * SRS 5.4 — the laboratory.
 *
 * TWO DECISIONS WORTH STATING
 * ---------------------------
 * 1. A CORRECTED RESULT DOES NOT OVERWRITE THE FIRST ONE. Re-entering results
 *    voids the previous set and appends a new one, so the old value stays
 *    readable with who entered it and when. It is FR-9.8's principle applied to
 *    clinical data, and it is the only way to answer "what did the doctor see
 *    when they prescribed this?"
 *
 * 2. FR-4.6's payment hold blocks RELEASE, never ENTRY. The technician types
 *    the result whatever the bill says — the work is done and the sample will
 *    not keep — and the sheet is what is withheld. A system that refused the
 *    entry would simply mean results kept on paper until somebody paid, which
 *    is the outcome the setting exists to avoid.
 */
final readonly class LabService implements LabServiceContract
{
    public function __construct(
        private OrderRepository $orders,
        private CatalogRepository $catalog,
        private VisitRepository $visits,
        private BillingRepository $bills,
        private SettingsRepository $settingsRepository,
        private AuditTrail $audit,
        private DocumentBuilder $documents,
        private UnitOfWork $work,
    ) {
    }

    public function queue(HospitalContext $context, array $filters = []): array
    {
        $context->assertCan('lab', AccessLevel::View);

        $status = trim((string) ($filters['status'] ?? ''));

        $statuses = $status === ''
            // The work still to do — the SAME list the badge counts, and named
            // in one place so the two cannot drift apart again. See
            // OrderRepository::LAB_OPEN_STATUSES.
            ? OrderRepository::LAB_OPEN_STATUSES
            // Every status a lab order is ever written with, and nothing else:
            // `oneOf` REFUSES an unknown value rather than ignoring it, so a
            // word that is not here fails the whole screen instead of
            // returning an empty list.
            : [Input::oneOf($filters, 'status', ['ordered', 'collected', 'done'])];

        $percent = HospitalSettings::load($this->settingsRepository, $context->branchId)
            ->depositReleasePercent();

        return array_map(static function (array $row) use ($percent): array {
            // WHETHER THIS TEST HAS BEEN PAID FOR, said in one word on the row.
            //
            // "After payment and cashier clearance, automatically notify the
            // laboratory. Display the requested tests to laboratory staff for
            // processing." The notification fires once; this is what the screen
            // says ever after, so an attendant who was not watching the bell at
            // six still knows which samples to take.
            //
            // A null balance means no live bill was found — a voided one, or a
            // visit charged nothing. Reported as `unknown` rather than guessed
            // either way: "paid" would send an attendant to work nobody has
            // been charged for, and "unpaid" would hold up a test that was
            // never going to be billed.
            $bill = $row['bill_id'] === null ? null : [
                'status'      => $row['bill_status'] ?? '',
                'total'       => $row['bill_total'] ?? 0,
                'paid'        => $row['bill_paid'] ?? 0,
                'balance'     => $row['balance'] ?? 0,
                'released_at' => $row['bill_released_at'] ?? null,
                // The gated charges. Omitting it does not fail loudly —
                // the gate reads an absent key as "nothing must be paid
                // in full" and releases on any payment at all.
                'pay_first'   => $row['bill_pay_first'] ?? 0,
            ];

            $decision = ReleaseGate::decide($bill, $percent);

            // The same four words as before plus two, and the two are the point
            // of the change: `deposit` says the hospital's deposit has been
            // met, `released` says an administrator said so anyway. A lab
            // attendant reads one word and knows whether to pick up the sample.
            $row['feeState'] = match (true) {
                $bill === null              => 'unknown',
                $decision->because === 'paid' => 'paid',
                $decision->allowed          => $decision->because,   // deposit | approved
                default                     => 'unpaid',
            };

            // What would have to be paid to release it — never the whole
            // balance. See `ReleaseDecision::$shortfall`.
            $row['feeShortfall'] = $decision->shortfall;

            // The raw material goes back out of the row: a screen asked for one
            // word, not for the bill's arithmetic a second time.
            unset($row['bill_total'], $row['bill_paid'], $row['bill_released_at']);

            return $row;
        }, $this->orders->labQueue($context->branchFilterFor('lab'), $statuses));
    }

    public function show(HospitalContext $context, string $orderId): array
    {
        $context->assertCan('lab', AccessLevel::View);

        $order = $this->requireOrder($context, $orderId);

        return [
            'order'   => $order,
            // The FIELDS the catalogue defines (FR-4.3) are sent alongside the
            // results, so the technician's screen can render a blank form for a
            // test nobody has started.
            'fields'  => $this->catalog->fieldsOf((string) $order['lab_test_id']),
            'results' => $this->orders->resultsFor($orderId),
            'paid'    => $this->isPaid($context, $order),
        ];
    }

    public function collect(HospitalContext $context, string $orderId): array
    {
        $context->assertCan('lab', AccessLevel::All);

        $order = $this->requireOrder($context, $orderId);

        if ($order['status'] !== 'ordered') {
            throw new \DomainException('That sample is already collected.');
        }

        $this->work->write($context, 'Marking a sample collected', function (WriteStamp $stamp) use ($orderId, $context): void {
            $this->orders->updateLabOrder($orderId, [
                'status'       => 'collected',
                'collected_at' => $stamp->at,
                'collected_by' => $context->userId,
            ], $stamp);
        });

        return $this->show($context, $orderId);
    }

    public function enterResults(HospitalContext $context, string $orderId, array $input): array
    {
        $context->assertCan('lab', AccessLevel::All);

        $order  = $this->requireOrder($context, $orderId);
        $fields = $this->catalog->fieldsOf((string) $order['lab_test_id']);

        if ($fields === []) {
            throw new ServiceException(
                sprintf(
                    'The test "%s" has no result fields configured. An administrator must add them before results can be entered.',
                    (string) $order['test_name'],
                ),
                layer: 'service.hospital.lab',
                code:  409,
            );
        }

        // A FIELD HAS TO BE NAMEABLE BY SOMEONE STANDING AT THE BENCH.
        // This used to take the field's UUID and nothing else, and the help
        // text sent the technician to the RESULT SHEET to read it — but
        // `resultSheet()` refuses until results exist, so the id could not be
        // looked up before it was needed. It is matched three ways now:
        // by id, by the field's name, and — when the test defines exactly one
        // field, which is every test that took the default — by leaving the
        // box empty.
        $byId   = [];
        $byName = [];

        foreach ($fields as $field) {
            $byId[(string) $field['id']] = $field;
            $byName[mb_strtolower(trim((string) $field['field_name']))] = $field;
        }

        $names = implode(', ', array_map(static fn (array $f): string => (string) $f['field_name'], $fields));

        $rows    = Input::rows($input, 'results', min: 1, max: 100);
        $entered = [];

        foreach ($rows as $i => $row) {
            $ref = trim((string) ($row['field_id'] ?? ''));

            if ($ref === '' && \count($fields) === 1) {
                $ref = (string) $fields[0]['id'];
            }

            $fieldId = $byId[$ref]['id']
                ?? $byName[mb_strtolower($ref)]['id']
                ?? null;

            if ($fieldId === null) {
                throw Input::refuse('results', sprintf(
                    // The refusal NAMES the choices, so the technician never
                    // has to go and find them. That is the whole repair: an
                    // error that answers its own question.
                    'Line %d does not name a field of this test. This test reports: %s.',
                    $i + 1,
                    $names,
                ));
            }

            $fieldId = (string) $fieldId;

            $value = trim((string) ($row['value'] ?? ''));

            if ($value === '') {
                continue;   // a field left blank is simply not reported
            }

            $field     = $byId[$fieldId];
            $entered[] = [
                'field'    => $field,
                'value'    => mb_substr($value, 0, 255),
                // FR-4.4: computed here and STORED, so the printed sheet and
                // the screen agree even if the reference range is edited later.
                // The range is snapshotted onto the result row for the same
                // reason.
                'abnormal' => ReferenceRange::isAbnormal($field, $value),
            ];
        }

        if ($entered === []) {
            throw Input::refuse('results', 'Enter at least one result.');
        }

        $isCorrection = $this->orders->resultsFor($orderId) !== [];

        $this->work->write($context, 'Entering lab results', function (WriteStamp $stamp) use ($context, $orderId, $order, $entered, $isCorrection): void {
            if ($isCorrection) {
                // See the class note: superseded, never overwritten.
                $this->orders->voidResultsOf(
                    $orderId,
                    'Superseded by a corrected result',
                    $stamp,
                );
            }

            foreach ($entered as $result) {
                $field = $result['field'];

                $this->orders->insertResult([
                    'id'           => Uuid::v4()->value,
                    'lab_order_id' => $orderId,
                    'field_id'     => (string) $field['id'],
                    'field_name'   => (string) $field['field_name'],
                    'unit'         => $field['unit'],
                    'value'        => $result['value'],
                    'normal_min'   => $field['normal_min'],
                    'normal_max'   => $field['normal_max'],
                    'is_abnormal'  => $result['abnormal'] ? 1 : 0,
                    'entered_at'   => $stamp->at,
                    'entered_by'   => $context->userId,
                ], $stamp);
            }

            $this->orders->updateLabOrder($orderId, [
                'status'       => 'done',
                'completed_at' => $stamp->at,
                'completed_by' => $context->userId,
                // A sample never formally collected but reported on is
                // backfilled rather than left null: the sheet prints a
                // collection time, and a blank there reads as a missing step.
                'collected_at' => $order['collected_at'] ?? $stamp->at,
                'collected_by' => $order['collected_by'] ?? $context->userId,
            ], $stamp);

            $this->advanceVisit($context, (string) $order['visit_id'], $stamp);

            // 5.12 and FR-3.7: "Doctor: results are ready." In-app only — no
            // SMS, no email, no running cost.
            //
            // TO THE DOCTOR WHO ORDERED IT, AND NOT THE OTHER SIX. This used to
            // set `audience_role` AND `audience_user_id`, which
            // `AuditRepository::unreadFor()` matches with an OR — so every
            // doctor in the hospital was told about every patient's results.
            // "Restrict patient visibility to the assigned doctor" makes that
            // wrong rather than merely noisy.
            //
            // The role is still the fallback when nothing recorded who ordered
            // it: a result nobody is told about is worse than one the
            // department hears, and an order with a null `ordered_by` is one
            // the console's own sub-dispatch placed before `visit.open` could
            // name a doctor.
            $orderedBy = ($order['ordered_by'] ?? null) === null ? null : (string) $order['ordered_by'];

            $this->audit->tell(
                $stamp,
                role:     $orderedBy === null ? Role::Doctor->value : null,
                userId:   $orderedBy,
                kind:     'lab.results_ready',
                title:    sprintf('Results ready: %s', (string) $order['test_name']),
                body:     sprintf('%s — visit %s', (string) ($order['patient_name'] ?? ''), (string) ($order['visit_no'] ?? '')),
                entity:   'lab_order',
                entityId: $orderId,
            );
        });

        $this->audit->record(
            $context->branchId, $context->userId, $context->username,
            $isCorrection ? 'lab.results_corrected' : 'lab.results_entered',
            'lab_order', $orderId, ['test' => $order['test_name']],
            $context->ip, $this->work->stampedNow(),
        );

        return $this->show($context, $orderId);
    }

    public function resultSheet(HospitalContext $context, string $orderId): array
    {
        $context->assertCan('lab', AccessLevel::View);

        $order    = $this->requireOrder($context, $orderId);
        $results  = $this->orders->resultsFor($orderId);
        $settings = HospitalSettings::load($this->settingsRepository, $context->branchId);

        if ($results === []) {
            throw new \DomainException('No results have been entered for this test yet.');
        }

        // FR-4.6, and only here. See the class note: the hold is on release.
        if ($settings->holdLabResultsUntilPaid() && !$this->isPaid($context, $order)) {
            throw new ServiceException(
                'This test has not been paid for. Results are released once the bill is settled.',
                layer:   'service.hospital.lab',
                context: ['order_id' => $orderId],
                code:    402,
            );
        }

        $sheet = $this->documents->labResults($settings, $order, $results, $context->fullName);

        $this->work->write($context, 'Releasing a lab result', function (WriteStamp $stamp) use ($context, $orderId, $order, $sheet): void {
            if (($order['released_at'] ?? null) === null) {
                $this->orders->updateLabOrder($orderId, ['released_at' => $stamp->at], $stamp);
            }

            // PRN-4: "Every print is logged."
            $this->audit->recordPrint([
                'id'           => Uuid::v4()->value,
                'document'     => 'lab_result',
                'document_id'  => $orderId,
                'printer'      => null,
                'is_duplicate' => $sheet['isDuplicate'] ? 1 : 0,
                'printed_by'   => $context->userId,
                'printed_at'   => $stamp->at,
            ], $stamp);
        });

        return $sheet;
    }

    /**
     * 4.1 step 5: "Back to the doctor." Once every test this visit is waiting
     * on is done, the visit leaves the lab queue.
     *
     * Only when EVERY test is done — a visit with three tests ordered must not
     * bounce back to the doctor after the first one, or the doctor reads a
     * partial picture and prescribes on it.
     */
    private function advanceVisit(HospitalContext $context, string $visitId, WriteStamp $stamp): void
    {
        $visit = $this->visits->find($visitId, $context->branchFilterFor('lab'));

        if ($visit === null || (string) $visit['status'] !== VisitStatus::WaitingLab->value) {
            return;
        }

        foreach ($this->orders->labOrdersFor($visitId) as $order) {
            if ((string) $order['status'] !== 'done') {
                return;
            }
        }

        $this->visits->update($visitId, ['status' => VisitStatus::LabDone->value], $stamp);

        $this->visits->logStatus([
            'id'          => Uuid::v4()->value,
            'visit_id'    => $visitId,
            'from_status' => VisitStatus::WaitingLab->value,
            'status'      => VisitStatus::LabDone->value,
            'changed_by'  => $context->userId === '' ? null : $context->userId,
            'changed_at'  => $stamp->at,
            'note'        => 'All ordered tests completed',
            'is_manual'   => 0,
        ], $stamp);
    }

    /**
     * Has the test been paid for?
     *
     * Judged on the VISIT'S BILL, not on the individual line: money is taken
     * against a bill, not against a line, so there is no way to say which of
     * five charges a part payment covered. The bill as a whole is the only
     * thing there is an answer about.
     *
     * "Settled" is no longer the same as "released" — a deposit or an
     * administrator's approval releases the work on a bill that is still open.
     * {@see ReleaseGate} is the one place that decides, and the laboratory, the
     * pharmacy and this method's own queue all ask it the same way.
     *
     * @param array<string, mixed> $order
     */
    private function isPaid(HospitalContext $context, array $order): bool
    {
        $bill = $this->bills->findForVisit((string) $order['visit_id'], $context->branchFilterFor('lab'));

        return ReleaseGate::decide(
            $bill,
            HospitalSettings::load($this->settingsRepository, $context->branchId)->depositReleasePercent(),
        )->allowed;
    }

    /** @return array<string, mixed> */
    private function requireOrder(HospitalContext $context, string $orderId): array
    {
        $order = $this->orders->findLabOrder($orderId, $context->branchFilterFor('lab'));

        if ($order === null) {
            throw new ServiceException(
                'That lab order was not found.',
                layer:   'service.hospital.lab',
                context: ['id' => $orderId],
                code:    404,
            );
        }

        return $order;
    }
}
