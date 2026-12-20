<?php

declare(strict_types=1);

namespace Plugins\Hospital\Application\Services;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ServiceException;
use Plugins\Hospital\API\Contracts\BillingServiceContract;
use Plugins\Hospital\API\Contracts\ClinicalServiceContract;
use Plugins\Hospital\API\Contracts\InpatientServiceContract;
use Plugins\Hospital\API\Contracts\MaternityServiceContract;
use Plugins\Hospital\API\Contracts\PatientServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Application\Context\WriteStamp;
use Plugins\Hospital\Application\Support\AuditTrail;
use Plugins\Hospital\Application\Support\Input;
use Plugins\Hospital\Application\Support\UnitOfWork;
use Plugins\Hospital\Domain\Services\Gestation;
use Plugins\Hospital\Domain\ValueObjects\AccessLevel;
use Plugins\Hospital\Domain\ValueObjects\AdmissionStatus;
use Plugins\Hospital\Domain\ValueObjects\BillItemType;
use Plugins\Hospital\Domain\ValueObjects\BirthOutcome;
use Plugins\Hospital\Domain\ValueObjects\CatalogKind;
use Plugins\Hospital\Domain\ValueObjects\DeliveryMode;
use Plugins\Hospital\Domain\ValueObjects\Money;
use Plugins\Hospital\Domain\ValueObjects\PregnancyStatus;
use Plugins\Hospital\Domain\ValueObjects\Uuid;
use Plugins\Hospital\Infrastructure\Persistence\CatalogRepository;
use Plugins\Hospital\Infrastructure\Persistence\MaternityRepository;
use Plugins\Hospital\Infrastructure\Persistence\VisitRepository;

/**
 * Maternity, as a service.
 *
 * THE RULES THIS CLASS EXISTS TO HOLD
 * -----------------------------------
 * 1. A due date is stored once and every gestational age is read from it.
 *    {@see Gestation}. The contact keeps the weeks it had when it was written,
 *    so an old contact does not change when the date is revised.
 *
 * 2. Nothing here creates a parallel record. An antenatal contact requires the
 *    real visit; a delivery requires a live admission of the same patient; a
 *    newborn is created through the patient contract, inside the birth's own
 *    transaction, so a baby is never a row that is not a patient.
 *
 * 3. The HIV result is not stored in this department. A contact records that
 *    the test was done and whether the result is known. The result is a
 *    screening, read through the clinical contract under the access that
 *    contract already applies, and it is never copied.
 *
 * 4. Charges go to the mother's bill through the billing contract, inside the
 *    delivery's transaction, idempotent per service and per delivery.
 *
 * 5. Nothing is hard-deleted. A void needs a reason, and a void that would leave
 *    something orphaned is refused with the record to void first named.
 */
final readonly class MaternityService implements MaternityServiceContract
{
    /** The first-born's order is 1. Ten babies in one delivery is past any register this system will see. */
    private const int MAX_BIRTH_ORDER = 9;

    public function __construct(
        private MaternityRepository $maternity,
        private VisitRepository $visits,
        private CatalogRepository $catalog,
        private InpatientServiceContract $inpatient,
        private PatientServiceContract $patients,
        private ClinicalServiceContract $clinical,
        private BillingServiceContract $billing,
        private AuditTrail $audit,
        private UnitOfWork $work,
    ) {
    }

    // ── The ANC register ─────────────────────────────────────────────────────

    public function pregnancies(HospitalContext $context, array $filters): array
    {
        $context->assertCan('maternity', AccessLevel::View);

        $paging = Input::paging($filters);
        $today  = $this->work->today();

        $result = $this->maternity->pregnancies(
            $context->branchFilterFor('maternity'),
            [
                'status'     => $this->optionalChoice($filters, 'status', array_column(PregnancyStatus::cases(), 'value')),
                'high_risk'  => $this->optionalFlag($filters, 'high_risk'),
                'patient_id' => Input::optionalUuid($filters, 'patient_id') ?? '',
                'edd_from'   => Input::date($filters, 'edd_from', required: false) ?? '',
                'edd_to'     => Input::date($filters, 'edd_to', required: false) ?? '',
            ],
            $paging['perPage'],
            $paging['offset'],
        );

        return [
            'data'    => array_map(fn(array $row): array => $this->withGestation($row, $today), $result['data']),
            'page'    => $paging['page'],
            'perPage' => $paging['perPage'],
            'total'   => $result['total'],
        ];
    }

    public function openPregnancy(HospitalContext $context, array $input): array
    {
        $context->assertCan('maternity', AccessLevel::Create);

        if ($context->branchId === null) {
            throw new ServiceException(
                'This account is not attached to a branch, so a pregnancy cannot be opened.',
                layer: 'service.hospital.maternity',
            );
        }

        $patientId = Input::uuid($input, 'patient_id');
        $this->patients->find($context, $patientId);

        $today = $this->work->today();
        $gravida = Input::int($input, 'gravida', min: 1, max: 20);
        $para    = Input::int($input, 'para', min: 0, max: 20, required: false) ?? 0;
        $this->assertObstetricCounts($gravida, $para);

        $lmp = Input::date($input, 'lmp', required: false);
        $this->assertNotFuture($lmp, 'lmp', 'The last menstrual period cannot be in the future.', $today);

        if ($lmp !== null) {
            // With an LMP the due date is worked out from it, and only from it.
            // Accepting a typed due date beside it would store two answers.
            if ($this->has($input, 'edd')) {
                throw Input::refuse('edd', 'Leave this empty when the LMP is known: the due date is worked out from it. Use "Revise due date" after a scan.');
            }

            $edd    = Gestation::dueDateFromLmp($lmp);
            $source = 'lmp';
        } else {
            // No LMP. The due date has to come from somewhere, and the only
            // honest source is a scan or the woman's own estimate.
            $edd    = Input::date($input, 'edd');
            $band   = Gestation::revisionBand(null, $today);
            $this->assertInBand($edd, $band, 'edd');
            $source = 'entered';
        }

        $id = Uuid::v4()->value;

        $this->work->write($context, 'Opening a pregnancy', function (WriteStamp $stamp) use (
            $context, $id, $patientId, $gravida, $para, $lmp, $edd, $source, $input
        ): void {
            if ($this->maternity->activePregnancyFor($patientId, $context->branchFilterFor('maternity')) !== null) {
                throw Input::refuse('patient_id', 'This patient already has an open pregnancy. Close it before opening another.');
            }

            $this->maternity->insertPregnancy([
                'id'                    => $id,
                'patient_id'            => $patientId,
                'gravida'               => $gravida,
                'para'                  => $para,
                'lmp'                   => $lmp,
                'edd'                   => $edd,
                'edd_source'            => $source,
                'edd_scan_date'         => null,
                'edd_revised_from'      => null,
                'edd_revision_reason'   => null,
                'edd_revised_at'        => null,
                'high_risk'             => Input::bool($input, 'high_risk') ? 1 : 0,
                'risk_factors'          => Input::optionalString($input, 'risk_factors', 1000),
                'blood_group'           => $this->bloodGroup($input),
                'status'                => PregnancyStatus::Active->value,
                'closed_at'             => null,
                'outcome_note'          => null,
                'notes'                 => Input::optionalString($input, 'notes', 2000),
            ], $stamp);
        });

        $this->log($context, 'pregnancy.opened', 'pregnancy', $id, ['patient_id' => $patientId, 'edd' => $edd]);

        return $this->pregnancy($context, $id);
    }

    public function pregnancy(HospitalContext $context, string $id): array
    {
        $context->assertCan('maternity', AccessLevel::View);

        $row    = $this->requirePregnancy($context, $id);
        $branch = $context->branchFilterFor('maternity');
        $today  = $this->work->today();

        $deliveries = $this->maternity->deliveries($branch, ['pregnancy_id' => $id], 50, 0)['data'];

        foreach ($deliveries as $i => $delivery) {
            $deliveries[$i]['births'] = $this->maternity->birthsOf((string) $delivery['id'], $branch);
        }

        return [
            'pregnancy'  => $this->withGestation($row, $today),
            'ancContacts' => array_map(
                fn(array $c): array => $this->ancView($context, $c),
                $this->maternity->ancByPregnancy($id, $branch),
            ),
            'deliveries' => $deliveries,
        ];
    }

    public function updatePregnancy(HospitalContext $context, string $id, array $input): array
    {
        $context->assertCan('maternity', AccessLevel::Create);

        $row   = $this->requirePregnancy($context, $id);
        $today = $this->work->today();
        $this->assertOpen($row);

        $columns = [];
        $gravida = $this->has($input, 'gravida') ? Input::int($input, 'gravida', min: 1, max: 20) : (int) $row['gravida'];
        $para    = $this->has($input, 'para') ? Input::int($input, 'para', min: 0, max: 20) : (int) $row['para'];

        if ($this->has($input, 'gravida') || $this->has($input, 'para')) {
            $this->assertObstetricCounts($gravida, $para);
            $columns['gravida'] = $gravida;
            $columns['para']   = $para;
        }

        if ($this->has($input, 'lmp')) {
            $lmp = Input::date($input, 'lmp');
            $this->assertNotFuture($lmp, 'lmp', 'The last menstrual period cannot be in the future.', $today);

            if ($lmp !== $row['lmp']) {
                $columns['lmp'] = $lmp;

                // A due date that came from a scan is the scan's answer and stays.
                // Otherwise the LMP is the source, and the date follows it.
                if ($row['edd_source'] !== 'scan') {
                    $columns['edd']        = Gestation::dueDateFromLmp($lmp);
                    $columns['edd_source'] = 'lmp';
                }
            }
        }

        if (\array_key_exists('high_risk', $input) && $this->has($input, 'high_risk')) {
            $columns['high_risk'] = Input::bool($input, 'high_risk') ? 1 : 0;
        }

        if (\array_key_exists('risk_factors', $input)) {
            $columns['risk_factors'] = Input::optionalString($input, 'risk_factors', 1000);
        }

        if (\array_key_exists('blood_group', $input)) {
            $columns['blood_group'] = $this->bloodGroup($input);
        }

        if (\array_key_exists('notes', $input)) {
            $columns['notes'] = Input::optionalString($input, 'notes', 2000);
        }

        if ($columns === []) {
            return $this->pregnancy($context, $id);
        }

        $this->work->write($context, 'Updating a pregnancy', function (WriteStamp $stamp) use ($id, $columns): void {
            $this->maternity->updatePregnancy($id, $columns, $stamp);
        });

        $this->log($context, 'pregnancy.updated', 'pregnancy', $id, ['changed' => array_keys($columns)]);

        return $this->pregnancy($context, $id);
    }

    public function reviseDueDate(HospitalContext $context, string $id, array $input): array
    {
        $context->assertCan('maternity', AccessLevel::Create);

        $row   = $this->requirePregnancy($context, $id);
        $this->assertOpen($row);

        $today   = $this->work->today();
        $edd     = Input::date($input, 'edd');
        $scanOn  = Input::date($input, 'scan_date', required: false);
        $reason  = Input::reason($input, 'reason');

        if ($edd === $row['edd']) {
            throw Input::refuse('edd', 'That is already the due date.');
        }

        $this->assertInBand($edd, Gestation::revisionBand($row['lmp'] === null ? null : (string) $row['lmp'], $today), 'edd');
        $this->assertNotFuture($scanOn, 'scan_date', 'The scan cannot be dated in the future.', $today);

        $this->work->write($context, 'Revising the due date', function (WriteStamp $stamp) use ($id, $row, $edd, $scanOn, $reason): void {
            $this->maternity->updatePregnancy($id, [
                'edd'                 => $edd,
                'edd_source'          => 'scan',
                'edd_scan_date'       => $scanOn,
                // What the date WAS, so the register can show a revision happened.
                'edd_revised_from'    => (string) $row['edd'],
                'edd_revision_reason' => $reason,
                'edd_revised_at'      => $stamp->at,
            ], $stamp);
        });

        $this->log($context, 'pregnancy.edd_revised', 'pregnancy', $id, [
            'from' => (string) $row['edd'], 'to' => $edd, 'reason' => $reason,
        ]);

        return $this->pregnancy($context, $id);
    }

    public function closePregnancy(HospitalContext $context, string $id, array $input): array
    {
        $context->assertCan('maternity', AccessLevel::Create);

        $row = $this->requirePregnancy($context, $id);
        $this->assertOpen($row);

        $outcome = PregnancyStatus::parse(Input::oneOf($input, 'outcome', array_map(
            static fn(PregnancyStatus $s): string => $s->value,
            PregnancyStatus::closable(),
        )));
        $note = Input::reason($input, 'outcome_note');

        $this->work->write($context, 'Closing a pregnancy', function (WriteStamp $stamp) use ($id, $outcome, $note): void {
            $this->maternity->updatePregnancy($id, [
                'status'       => $outcome->value,
                'closed_at'    => $stamp->at,
                'outcome_note' => $note,
            ], $stamp);
        });

        $this->log($context, 'pregnancy.closed', 'pregnancy', $id, ['outcome' => $outcome->value]);

        return $this->pregnancy($context, $id);
    }

    public function voidPregnancy(HospitalContext $context, string $id, array $input): array
    {
        $context->assertCan('maternity', AccessLevel::All);

        $this->requirePregnancy($context, $id);
        $reason = Input::reason($input);

        if ($this->maternity->liveDeliveriesOfPregnancy($id) !== []) {
            throw Input::refuse('reason', 'This pregnancy has a delivery recorded. Void the delivery first.');
        }

        if ($this->maternity->liveAncFor($id) !== []) {
            throw Input::refuse('reason', 'This pregnancy has antenatal contacts recorded. Void them first.');
        }

        $this->work->write($context, 'Voiding a pregnancy', function (WriteStamp $stamp) use ($id, $reason): void {
            $this->maternity->voidPregnancy($id, $reason, $stamp);
        });

        $this->log($context, 'pregnancy.voided', 'pregnancy', $id, ['reason' => $reason]);

        return ['id' => $id, 'voided' => true];
    }

    // ── Antenatal contacts ───────────────────────────────────────────────────

    public function ancContacts(HospitalContext $context, array $filters): array
    {
        $context->assertCan('maternity', AccessLevel::View);

        $paging = Input::paging($filters);
        $result = $this->maternity->ancs(
            $context->branchFilterFor('maternity'),
            [
                'pregnancy_id' => Input::optionalUuid($filters, 'pregnancy_id') ?? '',
                'patient_id'   => Input::optionalUuid($filters, 'patient_id') ?? '',
                'contact_no'   => Input::int($filters, 'contact_no', min: 1, max: 8, required: false) ?? '',
                'from'         => Input::date($filters, 'from', required: false) ?? '',
                'to'           => Input::date($filters, 'to', required: false) ?? '',
            ],
            $paging['perPage'],
            $paging['offset'],
        );

        return [
            'data'    => array_map(fn(array $c): array => $this->ancView($context, $c), $result['data']),
            'page'    => $paging['page'],
            'perPage' => $paging['perPage'],
            'total'   => $result['total'],
        ];
    }

    public function recordAncContact(HospitalContext $context, string $pregnancyId, array $input): array
    {
        $context->assertCan('maternity', AccessLevel::Create);

        $pregnancy = $this->requirePregnancy($context, $pregnancyId);
        $this->assertOpen($pregnancy);

        $branch  = $context->branchFilterFor('maternity');
        $visitId = Input::uuid($input, 'visit_id');
        $this->requireVisit($context, $visitId, (string) $pregnancy['patient_id']);

        if ($this->maternity->ancForVisit($visitId, $branch) !== null) {
            throw Input::refuse('visit_id', 'This visit already has an antenatal contact recorded.');
        }

        $contactNo = Input::int($input, 'contact_no', min: 1, max: 8);
        $contactOn = Input::date($input, 'contact_date', required: false) ?? $this->work->today();
        $this->assertContactDate($pregnancy, $contactOn);

        $age = Gestation::ageAt($contactOn, (string) $pregnancy['edd']);

        if ($age === null) {
            throw Input::refuse('contact_date', 'That date is before this pregnancy could have begun.');
        }

        $columns = $this->ancColumns($input, partial: false, contactOn: $contactOn);
        $this->assertHivConsistent($context, $columns, null, $visitId);

        $id = Uuid::v4()->value;

        $this->work->write($context, 'Recording an antenatal contact', function (WriteStamp $stamp) use (
            $context, $id, $pregnancy, $pregnancyId, $visitId, $contactNo, $contactOn, $age, $columns, $branch
        ): void {
            if ($this->maternity->ancNumberTaken($pregnancyId, $contactNo, null, $branch)) {
                throw Input::refuse('contact_no', sprintf(
                    'Contact %d is already recorded for this pregnancy. Open that contact to correct it.',
                    $contactNo,
                ));
            }

            $this->maternity->insertAnc([
                'id'            => $id,
                'pregnancy_id'  => $pregnancyId,
                'visit_id'      => $visitId,
                'patient_id'    => (string) $pregnancy['patient_id'],
                'contact_no'    => $contactNo,
                'contact_date'  => $contactOn,
                'gestation_weeks' => $age['weeks'],
            ] + $columns, $stamp);
        });

        $this->log($context, 'anc.recorded', 'pregnancy', $pregnancyId, [
            'contact_no' => $contactNo, 'visit_id' => $visitId, 'weeks' => $age['weeks'],
        ]);

        return $this->ancContact($context, $id);
    }

    public function ancContact(HospitalContext $context, string $id): array
    {
        $context->assertCan('maternity', AccessLevel::View);

        $row = $this->maternity->anc($id, $context->branchFilterFor('maternity'));

        if ($row === null) {
            throw Input::refuse('id', 'That antenatal contact was not found.');
        }

        return $this->ancView($context, $row);
    }

    public function updateAncContact(HospitalContext $context, string $id, array $input): array
    {
        $context->assertCan('maternity', AccessLevel::Create);

        $row       = $this->ancContact($context, $id);
        $pregnancy = $this->requirePregnancy($context, (string) $row['pregnancy_id']);
        $this->assertOpen($pregnancy);

        $branch = $context->branchFilterFor('maternity');
        $columns = $this->ancColumns($input, partial: true, contactOn: $this->has($input, 'contact_date') ? Input::date($input, 'contact_date') : (string) $row['contact_date']);

        if (\array_key_exists('contact_no', $columns) && $columns['contact_no'] !== null) {
            if ($this->maternity->ancNumberTaken((string) $row['pregnancy_id'], (int) $columns['contact_no'], $id, $branch)) {
                throw Input::refuse('contact_no', sprintf(
                    'Contact %d is already recorded for this pregnancy.',
                    (int) $columns['contact_no'],
                ));
            }
        }

        if ($this->has($input, 'contact_date')) {
            $contactOn = Input::date($input, 'contact_date');
            $this->assertContactDate($pregnancy, $contactOn);

            $age = Gestation::ageAt($contactOn, (string) $pregnancy['edd']);

            if ($age === null) {
                throw Input::refuse('contact_date', 'That date is before this pregnancy could have begun.');
            }

            $columns['contact_date']    = $contactOn;
            $columns['gestation_weeks'] = $age['weeks'];
        }

        $this->assertHivConsistent($context, $columns, $row, (string) $row['visit_id']);

        if ($columns === []) {
            return $row;
        }

        $this->work->write($context, 'Updating an antenatal contact', function (WriteStamp $stamp) use ($id, $columns): void {
            $this->maternity->updateAnc($id, $columns, $stamp);
        });

        $this->log($context, 'anc.updated', 'anc', $id, ['changed' => array_keys($columns)]);

        return $this->ancContact($context, $id);
    }

    public function voidAncContact(HospitalContext $context, string $id, array $input): array
    {
        $context->assertCan('maternity', AccessLevel::All);

        $row    = $this->ancContact($context, $id);
        $reason = Input::reason($input);

        $this->work->write($context, 'Voiding an antenatal contact', function (WriteStamp $stamp) use ($id, $reason): void {
            $this->maternity->voidAnc($id, $reason, $stamp);
        });

        $this->log($context, 'anc.voided', 'anc', $id, ['reason' => $reason, 'contact_no' => $row['contact_no']]);

        return ['id' => $id, 'voided' => true];
    }

    // ── Deliveries ───────────────────────────────────────────────────────────

    public function deliveries(HospitalContext $context, array $filters): array
    {
        $context->assertCan('maternity', AccessLevel::View);

        $paging = Input::paging($filters);
        $from   = Input::date($filters, 'from', required: false);
        $to     = Input::date($filters, 'to', required: false);

        $result = $this->maternity->deliveries(
            $context->branchFilterFor('maternity'),
            [
                'pregnancy_id'     => Input::optionalUuid($filters, 'pregnancy_id') ?? '',
                'patient_id'       => Input::optionalUuid($filters, 'patient_id') ?? '',
                'mode'             => $this->optionalChoice($filters, 'mode', array_column(DeliveryMode::cases(), 'value')),
                'maternal_outcome' => $this->optionalChoice($filters, 'maternal_outcome', ['alive', 'died']),
                // A closed window: "to" includes its whole day.
                'from' => $from === null ? '' : $from . ' 00:00:00',
                'to'   => $to === null ? '' : (new \DateTimeImmutable($to))->modify('+1 day')->format('Y-m-d 00:00:00'),
            ],
            $paging['perPage'],
            $paging['offset'],
        );

        return [
            'data'    => $result['data'],
            'page'    => $paging['page'],
            'perPage' => $paging['perPage'],
            'total'   => $result['total'],
        ];
    }

    public function recordDelivery(HospitalContext $context, string $pregnancyId, array $input): array
    {
        $context->assertCan('maternity', AccessLevel::Create);

        $pregnancy = $this->requirePregnancy($context, $pregnancyId);
        $this->assertOpen($pregnancy);

        $branch      = $context->branchFilterFor('maternity');
        $admissionId = Input::uuid($input, 'admission_id');
        $admission   = $this->inpatient->show($context, $admissionId)['admission'];

        if (!AdmissionStatus::parse((string) $admission['status'])->isLive()) {
            throw Input::refuse('admission_id', 'That patient is no longer on the ward. The delivery has to be recorded while she is in.');
        }

        if ((string) $admission['patient_id'] !== (string) $pregnancy['patient_id']) {
            throw Input::refuse('admission_id', 'That admission is for a different patient.');
        }

        if ($this->maternity->liveDeliveryForAdmission($admissionId, $branch) !== null) {
            throw Input::refuse('admission_id', 'This admission already has a delivery recorded.');
        }

        $deliveredAt = $this->instant($input, 'delivered_at', required: true);
        $this->assertNotFutureInstant($deliveredAt, 'delivered_at');

        if ($deliveredAt < (string) $admission['admitted_at']) {
            throw Input::refuse('delivered_at', 'The delivery cannot be before the admission.');
        }

        $labourOnset = $this->instant($input, 'labour_onset_at', required: false);

        if ($labourOnset !== null && $labourOnset > $deliveredAt) {
            throw Input::refuse('labour_onset_at', 'Labour starts before the delivery, so it cannot be after it.');
        }

        $columns = $this->deliveryColumns($input, partial: false);
        $this->assertDeliveryOutcome($columns);
        $columns = $this->reconcileDeath($columns);

        $referOut = Input::bool($input, 'refer_out');
        $referral = $referOut ? $this->referralInput($context, $input, (string) $pregnancy['patient_id']) : null;

        $services = $this->serviceFees($input, $branch);

        $id = Uuid::v4()->value;

        $this->work->write($context, 'Recording a delivery', function (WriteStamp $stamp) use (
            $context, $id, $pregnancyId, $pregnancy, $admission, $admissionId, $deliveredAt, $labourOnset, $columns,
            $referral, $services
        ): void {
            // The referral first, so its id is known when the delivery row is written.
            $referralId = null;

            if ($referral !== null) {
                $referralId = (string) $this->clinical->refer($context, $referral)['id'];
            }

            // Fees go on the MOTHER'S bill — the admission's visit — under
            // billing's own rules, in this transaction, once per service.
            $charged = 0;
            $sources = [];

            if ($services !== []) {
                $lines = [];

                foreach ($services as $service) {
                    $source    = substr(hash('sha256', $id . '|' . $service['id']), 0, 36);
                    $sources[] = $source;

                    $lines[] = ChargeLine::of(
                        type:        BillItemType::Service,
                        itemId:      $service['id'],
                        description: $service['name'],
                        quantity:    1,
                        unitPrice:   Money::of($service['price']),
                        sourceId:    $source,
                    );
                }

                $this->billing->charge($context, $stamp, (string) $admission['visit_id'], $lines);

                $charged = array_sum(array_map(static fn(ChargeLine $l): int => $l->total()->amount, $lines));
            }

            $this->maternity->insertDelivery([
                'id'              => $id,
                'pregnancy_id'    => $pregnancyId,
                'admission_id'    => $admissionId,
                'visit_id'        => (string) $admission['visit_id'],
                'patient_id'      => (string) $pregnancy['patient_id'],
                'labour_onset_at' => $labourOnset,
                'delivered_at'    => $deliveredAt,
                'referral_id'     => $referralId,
                'charged_amount'  => $charged,
                // Kept so the void can withdraw exactly what it raised. The
                // source ids are derived from the delivery and the service,
                // but the SERVICE list is not stored anywhere else, so without
                // this the charges could never be found again.
                'charged_sources' => $sources === [] ? null : json_encode($sources, JSON_THROW_ON_ERROR),
            ] + $columns, $stamp);

            // The episode ends with the delivery. Its status is set here and
            // not picked by hand, so "delivered" always has a delivery behind it.
            $this->maternity->updatePregnancy($pregnancyId, [
                'status'    => PregnancyStatus::Delivered->value,
                'closed_at' => $stamp->at,
            ], $stamp);
        });

        $this->log($context, 'delivery.recorded', 'pregnancy', $pregnancyId, [
            'admission_id' => $admissionId, 'mode' => $columns['mode'], 'delivered_at' => $deliveredAt,
        ]);

        return $this->delivery($context, $id);
    }

    public function delivery(HospitalContext $context, string $id): array
    {
        $context->assertCan('maternity', AccessLevel::View);

        $row    = $this->requireDelivery($context, $id);
        $branch = $context->branchFilterFor('maternity');

        return $row + [
            'births'            => $this->maternity->birthsOf($id, $branch),
            'postnatalVisits'   => $this->maternity->postnatalOf($id, $branch),
        ];
    }

    public function updateDelivery(HospitalContext $context, string $id, array $input): array
    {
        $context->assertCan('maternity', AccessLevel::Create);

        $row    = $this->requireDelivery($context, $id);
        $branch = $context->branchFilterFor('maternity');
        $columns = $this->deliveryColumns($input, partial: true);

        // The birth and postnatal rows copy the delivery's date and day count.
        // Moving the date would leave them describing a different day, so it is
        // refused while they exist, and the person is told what to void.
        if ($this->has($input, 'delivered_at')) {
            if ($this->maternity->birthsOf($id, $branch) !== [] || $this->maternity->postnatalOf($id, $branch) !== []) {
                throw Input::refuse('delivered_at', 'Births or postnatal visits are recorded against this delivery\'s date. Void them before changing it.');
            }

            $deliveredAt = $this->instant($input, 'delivered_at', required: true);
            $this->assertNotFutureInstant($deliveredAt, 'delivered_at');
            $admission = $this->inpatient->show($context, (string) $row['admission_id'])['admission'];

            if ($deliveredAt < (string) $admission['admitted_at']) {
                throw Input::refuse('delivered_at', 'The delivery cannot be before the admission.');
            }

            $columns['delivered_at'] = $deliveredAt;
        }

        if ($this->has($input, 'labour_onset_at')) {
            $columns['labour_onset_at'] = $this->instant($input, 'labour_onset_at', required: true);
        }

        $merged = array_merge($row, $columns);
        $this->assertDeliveryOutcome($merged);

        // A living mother does not keep a death reason from an earlier correction.
        if (($merged['maternal_outcome'] ?? 'alive') !== 'died' && $merged['maternal_death_reason'] !== null) {
            $columns['maternal_death_reason'] = null;
        }

        if ($columns === []) {
            return $this->delivery($context, $id);
        }

        $this->work->write($context, 'Updating a delivery', function (WriteStamp $stamp) use ($id, $columns): void {
            $this->maternity->updateDelivery($id, $columns, $stamp);
        });

        $this->log($context, 'delivery.updated', 'delivery', $id, ['changed' => array_keys($columns)]);

        return $this->delivery($context, $id);
    }

    public function voidDelivery(HospitalContext $context, string $id, array $input): array
    {
        $context->assertCan('maternity', AccessLevel::All);

        $row    = $this->requireDelivery($context, $id);
        $branch = $context->branchFilterFor('maternity');
        $reason = Input::reason($input);

        if ($this->maternity->birthsOf($id, $branch) !== []) {
            throw Input::refuse('reason', 'This delivery has babies registered. Void them first.');
        }

        if ($this->maternity->postnatalOf($id, $branch) !== []) {
            throw Input::refuse('reason', 'This delivery has postnatal visits recorded. Void them first.');
        }

        // THE FEE IS WITHDRAWN, NOT USED AS A REASON TO REFUSE.
        //
        // This used to refuse outright whenever `charged_amount` was above
        // zero, telling the midwife to have the charge reversed at the billing
        // desk first. That was a one-way door: nothing ever writes
        // `charged_amount` back down, so once the cashier HAD reversed it the
        // delivery was still unvoidable, and the refusal was quoting a column
        // that no longer described the bill.
        //
        // `withdrawCharge()` takes each line back under billing's own rules,
        // inside this transaction, and refuses on its own account if the
        // mother has already paid — which is the one case that really is a
        // refund and really does belong at the billing desk. So the record and
        // the money move together, or neither moves.
        $sources = $this->chargedSourcesOf($row);

        $this->work->write($context, 'Voiding a delivery', function (WriteStamp $stamp) use (
            $context, $id, $row, $reason, $sources
        ): void {
            foreach ($sources as $source) {
                $this->billing->withdrawCharge(
                    $context,
                    $stamp,
                    (string) $row['visit_id'],
                    $source,
                    sprintf('Delivery voided: %s', $reason),
                );
            }

            if ($sources !== []) {
                $this->maternity->updateDelivery($id, ['charged_amount' => 0, 'charged_sources' => null], $stamp);
            }

            $this->maternity->voidDelivery($id, $reason, $stamp);

            // The episode reopens only if no other live delivery stands in its
            // place. The check runs AFTER the void, so this row is not counted.
            $pregnancyId = (string) $row['pregnancy_id'];

            if ($this->maternity->liveDeliveriesOfPregnancy($pregnancyId) === []) {
                $this->maternity->updatePregnancy($pregnancyId, [
                    'status'    => PregnancyStatus::Active->value,
                    'closed_at' => null,
                ], $stamp);
            }
        });

        $this->log($context, 'delivery.voided', 'delivery', $id, ['reason' => $reason]);

        return ['id' => $id, 'voided' => true];
    }

    /**
     * The bill-item sources one delivery raised.
     *
     * Tolerant of a row written before `charged_sources` existed, and of one
     * whose JSON cannot be read: both come back as an empty list rather than
     * throwing, because a void that cannot find its charges must still be able
     * to proceed — the alternative is the permanently unvoidable delivery this
     * column was added to prevent. A charge left behind is visible on the
     * bill; a record that cannot be corrected is visible nowhere.
     *
     * @param  array<string, mixed> $row
     * @return list<string>
     */
    private function chargedSourcesOf(array $row): array
    {
        $raw = $row['charged_sources'] ?? null;

        if (!\is_string($raw) || trim($raw) === '') {
            return [];
        }

        try {
            $decoded = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        if (!\is_array($decoded)) {
            return [];
        }

        return array_values(array_filter(
            array_map(static fn($v): string => \is_string($v) ? $v : '', $decoded),
            static fn(string $v): bool => $v !== '',
        ));
    }

    // ── Newborns ─────────────────────────────────────────────────────────────

    public function registerBirth(HospitalContext $context, string $deliveryId, array $input): array
    {
        $context->assertCan('maternity', AccessLevel::Create);

        $delivery = $this->requireDelivery($context, $deliveryId);
        $mother   = $this->patients->find($context, (string) $delivery['patient_id']);

        $sex     = Input::oneOf($input, 'sex', ['male', 'female', 'indeterminate']);
        $outcome = BirthOutcome::parse(Input::oneOf($input, 'outcome', array_column(BirthOutcome::cases(), 'value')));
        $apgar1  = Input::int($input, 'apgar_1', min: 0, max: 10, required: false);
        $apgar5  = Input::int($input, 'apgar_5', min: 0, max: 10, required: false);
        $this->assertApgar($outcome, $apgar1, $apgar5);

        $babyName = Input::optionalString($input, 'baby_name', 160);
        $id       = Uuid::v4()->value;

        $birthId = $this->work->write($context, 'Registering a birth', function (WriteStamp $stamp) use (
            $context, $id, $deliveryId, $delivery, $mother, $sex, $outcome, $apgar1, $apgar5, $babyName, $input
        ): string {
            $order = $this->maternity->nextBirthOrder($deliveryId);

            if ($order > self::MAX_BIRTH_ORDER) {
                throw Input::refuse('id', 'A delivery with more than nine babies is not recorded here. Speak to the records office.');
            }

            // The newborn becomes a patient here, inside this transaction.
            //
            // PatientService::register is gated on `patients` CREATE, which the
            // matrix does not give a midwife, a nurse or a doctor (they read
            // patients). Registering the baby is part of the birth, and the birth
            // is already gated on `maternity`, so the patient write is lent exactly
            // the level it needs, for this call only, at the scope the person already
            // has. The context is copied; nothing about the person's own rights changes.
            //
            // CREATE and not All: what is lent is the right to bring a record
            // into being, never the right to merge one away or to take an
            // allergy warning off it.
            $babyContext = $context->withGrants(array_merge($context->grants, [
                'patients' => AccessLevel::Create,
            ]));

            $motherName = (string) $mother['full_name'];
            $baby = $this->patients->register($babyContext, [
                'full_name'            => $babyName ?? mb_substr(sprintf('Baby %d of %s', $order, $motherName), 0, 200),
                'sex'                  => $sex === 'indeterminate' ? 'other' : $sex,
                'dob'                  => substr((string) $delivery['delivered_at'], 0, 10),
                'next_of_kin_name'     => mb_substr($motherName, 0, 160),
                'next_of_kin_relation' => 'mother',
            ]);

            $this->maternity->insertBirth([
                'id'                     => $id,
                'delivery_id'            => $deliveryId,
                'patient_id'             => (string) $baby['patient']['id'],
                'birth_order'            => $order,
                'birth_at'               => (string) $delivery['delivered_at'],
                'sex'                    => $sex,
                'outcome'                => $outcome->value,
                'birth_weight_g'         => Input::int($input, 'birth_weight_g', min: 200, max: 8000, required: false),
                'apgar_1'                => $apgar1,
                'apgar_5'                => $apgar5,
                'resuscitation_required' => Input::bool($input, 'resuscitation_required') ? 1 : 0,
                'congenital_abnormality' => Input::optionalString($input, 'congenital_abnormality', 1000),
                'breastfed_within_1h'    => $this->nullableFlag($input, 'breastfed_within_1h'),
                'bcg_given'              => Input::bool($input, 'bcg_given') ? 1 : 0,
                'polio0_given'           => Input::bool($input, 'polio0_given') ? 1 : 0,
            ], $stamp);

            return $id;
        });

        $this->log($context, 'birth.registered', 'delivery', $deliveryId, [
            'birth_id' => $birthId, 'outcome' => $outcome->value,
        ]);

        return $this->birth($context, $birthId);
    }

    public function updateBirth(HospitalContext $context, string $id, array $input): array
    {
        $context->assertCan('maternity', AccessLevel::Create);

        $row = $this->requireBirth($context, $id);

        if ($this->has($input, 'sex') && Input::oneOf($input, 'sex', ['male', 'female', 'indeterminate']) !== $row['sex']) {
            throw Input::refuse('sex', 'Sex is recorded when the birth is registered. Void this birth and register it again to correct it.');
        }

        $columns = [];

        if ($this->has($input, 'outcome')) {
            $columns['outcome'] = BirthOutcome::parse(Input::oneOf($input, 'outcome', array_column(BirthOutcome::cases(), 'value')))->value;
        }

        if ($this->has($input, 'birth_weight_g')) {
            $columns['birth_weight_g'] = Input::int($input, 'birth_weight_g', min: 200, max: 8000);
        }

        if ($this->has($input, 'apgar_1')) {
            $columns['apgar_1'] = Input::int($input, 'apgar_1', min: 0, max: 10);
        }

        if ($this->has($input, 'apgar_5')) {
            $columns['apgar_5'] = Input::int($input, 'apgar_5', min: 0, max: 10);
        }

        // The Apgar rule is checked against the state the row WILL have, so
        // changing the outcome and the score in one request cannot slip past it.
        $outcome = BirthOutcome::parse((string) ($columns['outcome'] ?? $row['outcome']));
        $apgar1  = \array_key_exists('apgar_1', $columns) ? $columns['apgar_1'] : $row['apgar_1'];
        $apgar5  = \array_key_exists('apgar_5', $columns) ? $columns['apgar_5'] : $row['apgar_5'];
        $this->assertApgar($outcome, $apgar1 === null ? null : (int) $apgar1, $apgar5 === null ? null : (int) $apgar5);

        if ($this->has($input, 'resuscitation_required')) {
            $columns['resuscitation_required'] = Input::bool($input, 'resuscitation_required') ? 1 : 0;
        }

        if (\array_key_exists('congenital_abnormality', $input)) {
            $columns['congenital_abnormality'] = Input::optionalString($input, 'congenital_abnormality', 1000);
        }

        if ($this->has($input, 'breastfed_within_1h')) {
            $columns['breastfed_within_1h'] = $this->nullableFlag($input, 'breastfed_within_1h');
        }

        if ($this->has($input, 'bcg_given')) {
            $columns['bcg_given'] = Input::bool($input, 'bcg_given') ? 1 : 0;
        }

        if ($this->has($input, 'polio0_given')) {
            $columns['polio0_given'] = Input::bool($input, 'polio0_given') ? 1 : 0;
        }

        if ($columns === []) {
            return $row;
        }

        $this->work->write($context, 'Updating a birth', function (WriteStamp $stamp) use ($id, $columns): void {
            $this->maternity->updateBirth($id, $columns, $stamp);
        });

        $this->log($context, 'birth.updated', 'birth', $id, ['changed' => array_keys($columns)]);

        return $this->birth($context, $id);
    }

    public function voidBirth(HospitalContext $context, string $id, array $input): array
    {
        $context->assertCan('maternity', AccessLevel::All);

        $this->requireBirth($context, $id);
        $reason = Input::reason($input);

        // The baby's PATIENT record is not voided here. A patient is a person
        // the hospital may have seen, and the patient contract owns that record.
        // The birth is withdrawn; the person is still on the register.
        $this->work->write($context, 'Voiding a birth', function (WriteStamp $stamp) use ($id, $reason): void {
            $this->maternity->voidBirth($id, $reason, $stamp);
        });

        $this->log($context, 'birth.voided', 'birth', $id, ['reason' => $reason]);

        return ['id' => $id, 'voided' => true];
    }

    // ── Postnatal ────────────────────────────────────────────────────────────

    public function postnatalVisits(HospitalContext $context, array $filters): array
    {
        $context->assertCan('maternity', AccessLevel::View);

        $paging = Input::paging($filters);
        $result = $this->maternity->postnatals(
            $context->branchFilterFor('maternity'),
            [
                'delivery_id' => Input::optionalUuid($filters, 'delivery_id') ?? '',
                'patient_id'  => Input::optionalUuid($filters, 'patient_id') ?? '',
                'from'        => Input::date($filters, 'from', required: false) ?? '',
                'to'          => Input::date($filters, 'to', required: false) ?? '',
            ],
            $paging['perPage'],
            $paging['offset'],
        );

        return [
            'data'    => $result['data'],
            'page'    => $paging['page'],
            'perPage' => $paging['perPage'],
            'total'   => $result['total'],
        ];
    }

    public function postnatalVisit(HospitalContext $context, string $id): array
    {
        $context->assertCan('maternity', AccessLevel::View);

        return $this->requirePostnatal($context, $id);
    }

    public function recordPostnatal(HospitalContext $context, string $deliveryId, array $input): array
    {
        $context->assertCan('maternity', AccessLevel::Create);

        $delivery = $this->requireDelivery($context, $deliveryId);
        $visitId  = Input::uuid($input, 'visit_id');
        $this->requireVisit($context, $visitId, (string) $delivery['patient_id']);

        if ($this->maternity->postnatalForVisit($visitId, $context->branchFilterFor('maternity')) !== null) {
            throw Input::refuse('visit_id', 'This visit already has a postnatal record.');
        }

        $contactOn = Input::date($input, 'contact_date', required: false) ?? $this->work->today();
        $day       = $this->dayAfterDelivery($delivery, $contactOn);
        $columns   = $this->postnatalColumns($input, partial: false);
        $id        = Uuid::v4()->value;

        $this->work->write($context, 'Recording a postnatal visit', function (WriteStamp $stamp) use (
            $id, $deliveryId, $visitId, $delivery, $contactOn, $day, $columns
        ): void {
            $this->maternity->insertPostnatal([
                'id'                 => $id,
                'delivery_id'        => $deliveryId,
                'visit_id'           => $visitId,
                'patient_id'         => (string) $delivery['patient_id'],
                'contact_date'       => $contactOn,
                'day_since_delivery' => $day,
            ] + $columns, $stamp);
        });

        $this->log($context, 'postnatal.recorded', 'delivery', $deliveryId, ['day' => $day, 'visit_id' => $visitId]);

        return $this->requirePostnatal($context, $id);
    }

    public function updatePostnatal(HospitalContext $context, string $id, array $input): array
    {
        $context->assertCan('maternity', AccessLevel::Create);

        $row     = $this->requirePostnatal($context, $id);
        $columns = $this->postnatalColumns($input, partial: true);

        if ($this->has($input, 'contact_date')) {
            $contactOn = Input::date($input, 'contact_date');
            $delivery  = $this->requireDelivery($context, (string) $row['delivery_id']);
            $columns['contact_date']       = $contactOn;
            $columns['day_since_delivery'] = $this->dayAfterDelivery($delivery, $contactOn);
        }

        if ($columns === []) {
            return $row;
        }

        $this->work->write($context, 'Updating a postnatal visit', function (WriteStamp $stamp) use ($id, $columns): void {
            $this->maternity->updatePostnatal($id, $columns, $stamp);
        });

        $this->log($context, 'postnatal.updated', 'postnatal', $id, ['changed' => array_keys($columns)]);

        return $this->requirePostnatal($context, $id);
    }

    public function voidPostnatal(HospitalContext $context, string $id, array $input): array
    {
        $context->assertCan('maternity', AccessLevel::All);

        $this->requirePostnatal($context, $id);
        $reason = Input::reason($input);

        $this->work->write($context, 'Voiding a postnatal visit', function (WriteStamp $stamp) use ($id, $reason): void {
            $this->maternity->voidPostnatal($id, $reason, $stamp);
        });

        $this->log($context, 'postnatal.voided', 'postnatal', $id, ['reason' => $reason]);

        return ['id' => $id, 'voided' => true];
    }

    // ── The counts ───────────────────────────────────────────────────────────

    public function indicators(HospitalContext $context, array $filters): array
    {
        $context->assertCan('maternity', AccessLevel::View);

        $today = $this->work->today();
        $from  = Input::date($filters, 'from', required: false) ?? substr($today, 0, 8) . '01';
        $to    = Input::date($filters, 'to', required: false) ?? $today;

        if ($from > $to) {
            throw Input::refuse('to', 'The end of the period is before the start.');
        }

        $branch = $context->branchFilterFor('maternity');

        $modes    = $this->maternity->deliveriesByMode($branch, $from, $to);
        $outcomes = $this->maternity->birthsByOutcome($branch, $from, $to);

        return [
            'from'              => $from,
            'to'                => $to,
            'ancByContactNumber' => $this->maternity->ancByContactNumber($branch, $from, $to),
            'deliveriesByMode'  => $modes,
            'birthsByOutcome'   => $outcomes,
            'totals'            => [
                'deliveries'        => array_sum(array_column($modes, 'count')),
                'births'            => array_sum(array_column($outcomes, 'count')),
                'lowBirthWeightLive' => $this->maternity->lowBirthWeightLive($branch, $from, $to),
                'maternalDeaths'    => $this->maternity->maternalDeaths($branch, $from, $to),
            ],
        ];
    }

    // ── Reads and shapes ─────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function requirePregnancy(HospitalContext $context, string $id): array
    {
        $row = $this->maternity->pregnancy($id, $context->branchFilterFor('maternity'));

        if ($row === null) {
            throw Input::refuse('id', 'That pregnancy was not found.');
        }

        return $row;
    }

    /** @return array<string, mixed> */
    private function requireDelivery(HospitalContext $context, string $id): array
    {
        $row = $this->maternity->delivery($id, $context->branchFilterFor('maternity'));

        if ($row === null) {
            throw Input::refuse('id', 'That delivery was not found.');
        }

        return $row;
    }

    /** @return array<string, mixed> */
    private function requireBirth(HospitalContext $context, string $id): array
    {
        $row = $this->maternity->birth($id, $context->branchFilterFor('maternity'));

        if ($row === null) {
            throw Input::refuse('id', 'That birth was not found.');
        }

        return $row;
    }

    /** @return array<string, mixed> */
    private function birth(HospitalContext $context, string $id): array
    {
        return $this->requireBirth($context, $id);
    }

    /** @return array<string, mixed> */
    private function requirePostnatal(HospitalContext $context, string $id): array
    {
        $row = $this->maternity->postnatal($id, $context->branchFilterFor('maternity'));

        if ($row === null) {
            throw Input::refuse('id', 'That postnatal visit was not found.');
        }

        return $this->postnatalView($row);
    }

    /**
     * The visit an antenatal or postnatal record hangs off. It must exist in this
     * branch and belong to the same patient as the episode it is written against.
     *
     * @return array<string, mixed>
     */
    private function requireVisit(HospitalContext $context, string $visitId, string $patientId): array
    {
        $visit = $this->visits->find($visitId, $context->branchFilterFor('visits'));

        if ($visit === null) {
            throw Input::refuse('visit_id', 'That visit was not found.');
        }

        if ((string) $visit['patient_id'] !== $patientId) {
            throw Input::refuse('visit_id', 'That visit belongs to a different patient.');
        }

        return $visit;
    }

    private function assertOpen(array $pregnancy): void
    {
        if (!PregnancyStatus::parse((string) $pregnancy['status'])->isOpen()) {
            throw Input::refuse('status', 'This pregnancy is closed. Only a void can change it now.');
        }
    }

    /** @param array<string, mixed> $row  @return array<string, mixed> */
    private function withGestation(array $row, string $today): array
    {
        $age = Gestation::ageAt($today, (string) $row['edd']);
        $row['gestation'] = $age === null ? null : $age + ['dueDate' => (string) $row['edd']];

        return $row;
    }

    /** @param array<string, mixed> $row  @return array<string, mixed> */
    private function ancView(HospitalContext $context, array $row): array
    {
        return $row + [
            'hivResult' => $this->hivResultFor($context, (string) $row['visit_id'], (bool) $row['hiv_test_done'], (bool) $row['hiv_result_known']),
        ];
    }

    /** @param array<string, mixed> $row  @return array<string, mixed> */
    private function postnatalView(array $row): array
    {
        if (\array_key_exists('maternal_temp_c', $row) && $row['maternal_temp_c'] !== null) {
            $row['maternal_temp_c'] = (float) $row['maternal_temp_c'];
        }

        return $row;
    }

    /**
     * What the screenings say about this visit's HIV test.
     *
     * The screening table is ClinicalService's, and ClinicalService gates reading
     * it on `vitals`. Someone who cannot read it sees that a result is known, and
     * is told that it is not theirs to see. They are never shown a result they
     * were not already allowed to see, and the contact does not expose one either.
     *
     * @return array{visible: bool, outcome?: string|null, screenedAt?: string|null, resultKnown: bool, testDone: bool}
     */
    private function hivResultFor(HospitalContext $context, string $visitId, bool $done, bool $known): array
    {
        $base = ['resultKnown' => $known, 'testDone' => $done];

        if (!$context->can('vitals', AccessLevel::View)) {
            return ['visible' => false] + $base;
        }

        foreach ($this->clinical->screeningsFor($context, $visitId) as $screening) {
            if ((string) ($screening['screening_type'] ?? '') === 'hiv') {
                return ['visible' => true, 'outcome' => (string) $screening['outcome'], 'screenedAt' => (string) $screening['screened_at']] + $base;
            }
        }

        return ['visible' => true, 'outcome' => null, 'screenedAt' => null] + $base;
    }

    /**
     * "Result known" is only true if the result has been recorded where it
     * belongs. The flag is a fact about the screening, so it is checked against
     * the screening and not trusted on its own.
     *
     * @param array<string, mixed>      $columns  what will be written
     * @param array<string, mixed>|null $existing the row being changed, or null for a new contact
     */
    private function assertHivConsistent(HospitalContext $context, array $columns, ?array $existing, string $visitId): void
    {
        $done  = \array_key_exists('hiv_test_done', $columns) ? (bool) $columns['hiv_test_done'] : (bool) ($existing['hiv_test_done'] ?? false);
        $known = \array_key_exists('hiv_result_known', $columns) ? (bool) $columns['hiv_result_known'] : (bool) ($existing['hiv_result_known'] ?? false);

        if ($known && !$done) {
            throw Input::refuse('hiv_result_known', 'Tick "HIV test done" first. A result cannot be known for a test that was not done.');
        }

        if (!$known) {
            return;
        }

        if (!$context->can('vitals', AccessLevel::View)) {
            throw Input::refuse('hiv_result_known', 'Your role cannot read screenings, so it cannot confirm the HIV result is recorded. Ask a nurse or midwife.');
        }

        $recorded = false;

        foreach ($this->clinical->screeningsFor($context, $visitId) as $screening) {
            if ((string) ($screening['screening_type'] ?? '') === 'hiv') {
                $recorded = true;
                break;
            }
        }

        if (!$recorded) {
            throw Input::refuse('hiv_result_known', 'Record the HIV result under Screenings first. This contact keeps only whether it is known.');
        }
    }

    // ── Input shapes ─────────────────────────────────────────────────────────

    /**
     * The antenatal fields. On a new contact an absent field is null (or false);
     * on an update it is left out, so a partial edit does not blank the rest.
     *
     * @param  array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function ancColumns(array $input, bool $partial, string $contactOn): array
    {
        $c = [];

        $take = function (string $field, callable $read, mixed $absent) use (&$c, $input, $partial): void {
            if (!$this->has($input, $field)) {
                if (!$partial) {
                    $c[$field] = $absent;
                }

                return;
            }

            $c[$field] = $read();
        };

        if ($partial && $this->has($input, 'contact_no')) {
            $c['contact_no'] = Input::int($input, 'contact_no', min: 1, max: 8);
        }

        $take('fundal_height_cm', fn(): ?int => Input::int($input, 'fundal_height_cm', min: 0, max: 60, required: false), null);
        $take('presentation', fn(): string => Input::oneOf($input, 'presentation', ['cephalic', 'breech', 'transverse', 'oblique', 'other']), null);
        $take('fetal_heart_rate', fn(): ?int => Input::int($input, 'fetal_heart_rate', min: 60, max: 220, required: false), null);
        $take('iptp_dose', fn(): ?int => Input::int($input, 'iptp_dose', min: 1, max: 6, required: false), null);
        $take('tt_dose', fn(): ?int => Input::int($input, 'tt_dose', min: 1, max: 5, required: false), null);
        $take('iron_folate_given', fn(): int => Input::bool($input, 'iron_folate_given') ? 1 : 0, 0);
        $take('itn_given', fn(): int => Input::bool($input, 'itn_given') ? 1 : 0, 0);
        $take('hiv_test_done', fn(): int => Input::bool($input, 'hiv_test_done') ? 1 : 0, 0);
        $take('hiv_result_known', fn(): int => Input::bool($input, 'hiv_result_known') ? 1 : 0, 0);
        $take('syphilis_test_done', fn(): int => Input::bool($input, 'syphilis_test_done') ? 1 : 0, 0);
        $take('next_appointment_on', fn(): ?string => Input::date($input, 'next_appointment_on', required: false), null);
        $take('notes', fn(): ?string => Input::optionalString($input, 'notes', 2000), null);

        if (isset($c['next_appointment_on'])) {
            if ($c['next_appointment_on'] <= $contactOn) {
                throw Input::refuse('next_appointment_on', 'The next appointment has to be after this contact.');
            }
        }

        return $c;
    }

    /**
     * The delivery fields a person fills in. The ones that describe WHEN and
     * WHERE the delivery happened are handled by the caller, because they need
     * the admission to check against.
     *
     * @param  array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function deliveryColumns(array $input, bool $partial): array
    {
        $c = [];

        $take = function (string $field, callable $read, mixed $absent) use (&$c, $input, $partial): void {
            if (!$this->has($input, $field)) {
                if (!$partial) {
                    $c[$field] = $absent;
                }

                return;
            }

            $c[$field] = $read();
        };

        if ($partial && !$this->has($input, 'mode')) {
            // leave the mode as it is
        } else {
            // Required on create: an absent mode is refused, never stored as null.
            $c['mode'] = DeliveryMode::parse(Input::oneOf($input, 'mode', array_column(DeliveryMode::cases(), 'value')))->value;
        }
        $take('place', fn(): string => Input::oneOf($input, 'place', ['labour_ward', 'theatre', 'maternity_ward', 'home', 'transit', 'other']), 'labour_ward');
        $take('conducted_by_id', fn(): ?string => Input::optionalUuid($input, 'conducted_by_id'), null);
        $take('conducted_by_name', fn(): ?string => Input::optionalString($input, 'conducted_by_name', 160), null);
        $take('first_stage_minutes', fn(): ?int => Input::int($input, 'first_stage_minutes', min: 0, max: 2880, required: false), null);
        $take('second_stage_minutes', fn(): ?int => Input::int($input, 'second_stage_minutes', min: 0, max: 1440, required: false), null);
        $take('third_stage_minutes', fn(): ?int => Input::int($input, 'third_stage_minutes', min: 0, max: 240, required: false), null);
        $take('blood_loss_ml', fn(): ?int => Input::int($input, 'blood_loss_ml', min: 0, max: 10000, required: false), null);
        $take('placenta_complete', fn(): ?int => $this->nullableFlag($input, 'placenta_complete'), null);
        $take('perineal_tear', fn(): string => Input::oneOf($input, 'perineal_tear', ['none', 'first', 'second', 'third', 'fourth']), null);
        $take('complications', fn(): ?string => Input::optionalString($input, 'complications', 2000), null);
        $take('maternal_outcome', fn(): string => Input::oneOf($input, 'maternal_outcome', ['alive', 'died'], default: 'alive'), 'alive');
        $take('maternal_death_reason', fn(): ?string => Input::optionalString($input, 'maternal_death_reason', 1000), null);

        return $c;
    }

    /**
     * A maternal death needs its reason. Checked against the row as it will be stored.
     *
     * @param array<string, mixed> $columns  the delivery as it will be stored
     */
    private function assertDeliveryOutcome(array $columns): void
    {
        $died = ($columns['maternal_outcome'] ?? 'alive') === 'died';

        if ($died && trim((string) ($columns['maternal_death_reason'] ?? '')) === '') {
            throw Input::refuse('maternal_death_reason', 'Say what happened. A maternal death has to be explained on the record.');
        }
    }

    /**
     * A living mother does not carry a death reason. A stale one from an earlier
     * correction is cleared rather than stored beside 'alive'.
     *
     * @param array<string, mixed> $columns
     * @return array<string, mixed>
     */
    private function reconcileDeath(array $columns): array
    {
        if (($columns['maternal_outcome'] ?? 'alive') !== 'died') {
            $columns['maternal_death_reason'] = null;
        }

        return $columns;
    }

    /**
     * The postnatal fields. Every one is optional: a midwife records what she
     * examined, and an examination with nothing found is still an examination.
     *
     * @param  array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function postnatalColumns(array $input, bool $partial): array
    {
        $c = [];

        $take = function (string $field, callable $read, mixed $absent) use (&$c, $input, $partial): void {
            if (!$this->has($input, $field)) {
                if (!$partial) {
                    $c[$field] = $absent;
                }

                return;
            }

            $c[$field] = $read();
        };

        $take('maternal_temp_c', fn(): ?float => Input::decimal($input, 'maternal_temp_c', 30.0, 45.0), null);
        $take('maternal_pulse', fn(): ?int => Input::int($input, 'maternal_pulse', min: 30, max: 220, required: false), null);
        $take('maternal_bp', fn(): ?string => Input::optionalString($input, 'maternal_bp', 12), null);
        $take('uterus', fn(): string => Input::oneOf($input, 'uterus', ['well_contracted', 'boggy', 'subinvoluted']), null);
        $take('lochia', fn(): string => Input::oneOf($input, 'lochia', ['normal', 'heavy', 'offensive']), null);
        $take('maternal_notes', fn(): ?string => Input::optionalString($input, 'maternal_notes', 2000), null);
        $take('newborn_weight_g', fn(): ?int => Input::int($input, 'newborn_weight_g', min: 200, max: 8000, required: false), null);
        $take('newborn_feeding', fn(): string => Input::oneOf($input, 'newborn_feeding', ['exclusive_breastfeeding', 'mixed', 'formula', 'not_feeding']), null);
        $take('cord', fn(): string => Input::oneOf($input, 'cord', ['dry_clean', 'wet', 'infected', 'separated']), null);
        $take('jaundice', fn(): int => Input::bool($input, 'jaundice') ? 1 : 0, 0);
        $take('newborn_notes', fn(): ?string => Input::optionalString($input, 'newborn_notes', 2000), null);
        $take('family_planning', fn(): string => Input::oneOf($input, 'family_planning', ['none', 'pop', 'coc', 'implant', 'injectable', 'iud', 'condom', 'lam', 'sterilisation', 'other']), null);
        $take('counselling_given', fn(): int => Input::bool($input, 'counselling_given') ? 1 : 0, 0);
        $take('counselling_notes', fn(): ?string => Input::optionalString($input, 'counselling_notes', 1000), null);

        return $c;
    }

    /**
     * The day after delivery, counted from the delivery's own date. A contact
     * cannot precede the birth or lie in the future.
     *
     * @param array<string, mixed> $delivery
     */
    private function dayAfterDelivery(array $delivery, string $contactOn): int
    {
        $deliveredOn = substr((string) $delivery['delivered_at'], 0, 10);

        if ($contactOn < $deliveredOn) {
            throw Input::refuse('contact_date', 'A postnatal contact cannot be before the delivery.');
        }

        $this->assertNotFuture($contactOn, 'contact_date', 'A postnatal contact cannot be in the future.', $this->work->today());

        return Gestation::daysBetween($deliveredOn, $contactOn);
    }

    /** @param array<string, mixed> $pregnancy */
    private function assertContactDate(array $pregnancy, string $contactOn): void
    {
        $this->assertNotFuture($contactOn, 'contact_date', 'An antenatal contact cannot be in the future.', $this->work->today());

        if ($pregnancy['lmp'] !== null && $contactOn < (string) $pregnancy['lmp']) {
            throw Input::refuse('contact_date', 'That date is before this pregnancy\'s last menstrual period.');
        }
    }

    private function assertObstetricCounts(int $gravida, int $para): void
    {
        if ($gravida < 1) {
            throw Input::refuse('gravida', 'Gravida counts this pregnancy, so it is at least 1.');
        }

        if ($para >= $gravida) {
            throw Input::refuse('para', 'Para counts births before this pregnancy, so it has to be less than gravida, which counts this one.');
        }
    }

    /**
     * A live birth or a neonatal death breathed at birth, so it carries an
     * Apgar score. A stillbirth never did, and a score against one is an entry
     * error to refuse, not to store.
     */
    private function assertApgar(BirthOutcome $outcome, ?int $apgar1, ?int $apgar5): void
    {
        if ($outcome->bornAlive()) {
            if ($apgar1 === null) {
                throw Input::refuse('apgar_1', 'A baby born alive needs an Apgar score at one minute.');
            }

            if ($apgar5 === null) {
                throw Input::refuse('apgar_5', 'A baby born alive needs an Apgar score at five minutes.');
            }

            return;
        }

        if ($apgar1 !== null || $apgar5 !== null) {
            throw Input::refuse('apgar_1', 'A stillborn baby has no Apgar score. Clear the scores, or correct the outcome.');
        }
    }

    /** @param array{min: string, max: string} $band */
    private function assertInBand(string $edd, array $band, string $field): void
    {
        if ($edd < $band['min'] || $edd > $band['max']) {
            throw Input::refuse($field, sprintf(
                'A due date between %s and %s is possible for this pregnancy. Check the date you typed.',
                $band['min'],
                $band['max'],
            ));
        }
    }

    private function assertNotFuture(?string $day, string $field, string $message, string $today): void
    {
        if ($day !== null && $day > $today) {
            throw Input::refuse($field, $message);
        }
    }

    private function assertNotFutureInstant(string $instant, string $field): void
    {
        if ($instant > $this->work->stampedNow()) {
            throw Input::refuse($field, 'That time is in the future.');
        }
    }

    /**
     * A date and time, as the branch's own zone. Datetime inputs are read the
     * way ScheduleService reads them, and refused in words when they do not parse.
     *
     * @param array<string, mixed> $input
     */
    private function instant(array $input, string $field, bool $required): ?string
    {
        $raw = trim((string) ($input[$field] ?? ''));

        if ($raw === '') {
            if ($required) {
                throw Input::refuse($field, 'This is required.');
            }

            return null;
        }

        try {
            $at = new \DateTimeImmutable($raw, $this->work->zone());
        } catch (\Throwable) {
            throw Input::refuse($field, 'Write the date and time as YYYY-MM-DD HH:MM.');
        }

        return $at->format('Y-m-d H:i:s');
    }

    /**
     * The fees a delivery raises. Each is a catalogued service, priced now and
     * copied onto the bill, like the registration fee at a visit.
     *
     * @param  array<string, mixed> $input
     * @return list<array{id: string, name: string, price: int}>
     */
    private function serviceFees(array $input, ?string $branchId): array
    {
        if (!\array_key_exists('service_ids', $input)) {
            return [];
        }

        // The console posts one comma-joined string (the multiple picker); an API
        // client may post a list. Both mean the same thing.
        $raw = \is_array($input['service_ids']) ? $input['service_ids'] : explode(',', (string) $input['service_ids']);

        $ids = array_values(array_unique(array_filter(
            array_map(static fn(mixed $v): string => strtolower(trim((string) $v)), $raw),
            static fn(string $v): bool => $v !== '',
        )));

        foreach ($ids as $id) {
            if (!Uuid::looksValid($id)) {
                throw Input::refuse('service_ids', 'One of the fees is not a valid reference.');
            }
        }

        if ($ids === []) {
            return [];
        }

        $services = $this->catalog->findMany(CatalogKind::Service, $ids, $branchId);

        if (array_diff($ids, array_keys($services)) !== []) {
            throw Input::refuse('service_ids', 'One or more fees are not in the catalogue.');
        }

        return array_map(static fn(string $id): array => [
            'id'    => $id,
            'name'  => (string) $services[$id]['name'],
            'price' => (int) $services[$id]['price'],
        ], $ids);
    }

    /**
     * The referral the delivery writes when the woman goes out. Refused here,
     * before any write, if this role may not raise one, so a midwife's delivery
     * is not rolled back halfway by a permission the referral itself refuses.
     *
     * @return array<string, mixed>
     */
    private function referralInput(HospitalContext $context, array $input, string $patientId): array
    {
        if (!$context->can('consultations', AccessLevel::Create)) {
            throw Input::refuse('refer_out', 'Your role cannot record a referral. A doctor or midwife has to.');
        }

        $facility = Input::string($input, 'referral_facility', 200);
        $reason   = Input::reason($input, 'referral_reason');
        $urgency  = Input::oneOf($input, 'referral_urgency', ['routine', 'urgent', 'emergency'], default: 'urgent');

        return [
            'direction'     => 'out',
            'patient_id'    => $patientId,
            'facility_name' => $facility,
            'reason'        => $reason,
            'urgency'       => $urgency,
        ];
    }

    /** Set when the key is present, so a partial update does not clear it. */
    private function has(array $input, string $key): bool
    {
        if (!\array_key_exists($key, $input)) {
            return false;
        }

        $value = $input[$key];

        if (\is_bool($value)) {
            return true;
        }

        if (\is_array($value) || $value === null) {
            return false;
        }

        return trim((string) $value) !== '';
    }

    /** A yes/no that may be genuinely unknown: null when not given, never false by default. */
    private function nullableFlag(array $input, string $key): ?int
    {
        if (!$this->has($input, $key)) {
            return null;
        }

        return Input::bool($input, $key) ? 1 : 0;
    }

    /** @param list<string> $allowed */
    private function optionalChoice(array $filters, string $key, array $allowed): string
    {
        $value = strtolower(trim((string) ($filters[$key] ?? '')));

        if ($value === '') {
            return '';
        }

        if (!\in_array($value, $allowed, true)) {
            throw Input::refuse($key, 'Choose one of: ' . implode(', ', $allowed) . '.');
        }

        return $value;
    }

    /** A filter flag: '1' or '0', or empty for "either". */
    private function optionalFlag(array $filters, string $key): string
    {
        $value = trim((string) ($filters[$key] ?? ''));

        return match (strtolower($value)) {
            '', 'any' => '',
            '1', 'true', 'yes' => '1',
            '0', 'false', 'no' => '0',
            default => throw Input::refuse($key, 'Choose yes or no.'),
        };
    }

    private function bloodGroup(array $input): ?string
    {
        $raw = Input::optionalString($input, 'blood_group', 8);

        if ($raw === null) {
            return null;
        }

        $group = strtoupper(str_replace(' ', '', $raw));

        if (!\in_array($group, ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'], true)) {
            throw Input::refuse('blood_group', 'Write the blood group as A+, A-, B+, B-, AB+, AB-, O+ or O-.');
        }

        return $group;
    }

    /** @param array<string, mixed> $details */
    private function log(HospitalContext $context, string $action, string $entity, string $id, array $details): void
    {
        $this->audit->record(
            $context->branchId, $context->userId, $context->username, $action,
            $entity, $id, $details, $context->ip, $this->work->stampedNow(),
        );
    }
}
