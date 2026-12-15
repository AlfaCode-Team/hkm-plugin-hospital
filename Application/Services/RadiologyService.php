<?php

declare(strict_types=1);

namespace Plugins\Hospital\Application\Services;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ServiceException;
use Plugins\Hospital\API\Contracts\BillingServiceContract;
use Plugins\Hospital\API\Contracts\RadiologyServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Application\Context\WriteStamp;
use Plugins\Hospital\Application\Support\AuditTrail;
use Plugins\Hospital\Application\Support\Input;
use Plugins\Hospital\Application\Support\UnitOfWork;
use Plugins\Hospital\Domain\Entities\Visit;
use Plugins\Hospital\Domain\ValueObjects\AccessLevel;
use Plugins\Hospital\Domain\ValueObjects\BillItemType;
use Plugins\Hospital\Domain\ValueObjects\CatalogKind;
use Plugins\Hospital\Domain\ValueObjects\ImagingModalityType;
use Plugins\Hospital\Domain\ValueObjects\ImagingStatus;
use Plugins\Hospital\Domain\ValueObjects\ImagingUrgency;
use Plugins\Hospital\Domain\ValueObjects\Money;
use Plugins\Hospital\Domain\ValueObjects\Uuid;
use Plugins\Hospital\Infrastructure\Persistence\BillingRepository;
use Plugins\Hospital\Infrastructure\Persistence\CatalogRepository;
use Plugins\Hospital\Infrastructure\Persistence\RadiologyRepository;
use Plugins\Hospital\Infrastructure\Persistence\VisitRepository;

/**
 * Imaging — SRS 5.4's laboratory pattern, applied to the scanner room.
 *
 * WHAT IS THE SAME AS THE LAB, AND WHY
 * ------------------------------------
 * An imaging request is an order raised against a visit, charged to that
 * visit's bill in the same transaction, worked by one department and resulted
 * back to the clinician. {@see LabService} solved that already, so this service
 * follows it: the same write shape through {@see UnitOfWork}, the same charge
 * through {@see BillingServiceContract::charge()}, the same audit line for every
 * clinical act, and the same rule that a corrected result is superseded and
 * never overwritten.
 *
 * WHAT IS DIFFERENT, AND WHY
 * --------------------------
 * 1. THE PRICE IS A CATALOGUE ROW. A modality's price is the `hms_services` row
 *    it owns, not a column of its own. Two prices for one scan is the failure
 *    this avoids: the cashier and the price list would disagree the first time
 *    somebody edited one of them.
 *
 * 2. NO RESULT HOLD. FR-4.6 holds a lab result's RELEASE until its bill is paid.
 *    No such setting exists for imaging, so none is applied here.
 *
 * 3. A REPORT HAS TWO BOXES, FINDINGS AND IMPRESSION. A radiologist writes what
 *    is seen and what it means as different things, and a single box is where
 *    the second one gets lost.
 *
 * CANCEL AND VOID ARE REFUSED WHILE THE CHARGE STANDS
 * ---------------------------------------------------
 * {@see BillingServiceContract} has no way to take one charge line off a bill.
 * A cancelled study that stays charged is exactly the discrepancy the charge
 * rule exists to prevent, so cancel and void check first and refuse until a
 * withdrawal exists. The check is a READ of the bill; the charge itself only
 * ever goes through the contract.
 */
final readonly class RadiologyService implements RadiologyServiceContract
{
    public function __construct(
        private RadiologyRepository $radiology,
        private CatalogRepository $catalog,
        private VisitRepository $visits,
        private BillingRepository $bills,
        private BillingServiceContract $billing,
        private AuditTrail $audit,
        private UnitOfWork $work,
    ) {
    }

    // ── Modalities ───────────────────────────────────────────────────────────

    public function listModalities(HospitalContext $context, array $filters): array
    {
        $context->assertCan('radiology', AccessLevel::View);

        $paging = Input::paging($filters, default: 50);
        $type   = trim((string) ($filters['modality_type'] ?? ''));

        $result = $this->radiology->listModalities(
            $context->branchFilterFor('radiology'),
            [
                'q'             => trim((string) ($filters['q'] ?? '')),
                'modality_type' => $type === '' ? null : ImagingModalityType::parse($type)->value,
                'state'         => Input::oneOf($filters, 'state', ['active', 'inactive', 'all'], 'active'),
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

    public function showModality(HospitalContext $context, string $id): array
    {
        $context->assertCan('radiology', AccessLevel::View);

        return $this->requireModality($context, $id);
    }

    public function createModality(HospitalContext $context, array $input): array
    {
        $context->assertCan('radiology', AccessLevel::All);

        $name       = Input::string($input, 'name', 160);
        $code       = strtoupper(Input::string($input, 'code', 16));
        $type       = ImagingModalityType::parse(Input::oneOf($input, 'modality_type', ImagingModalityType::values()));
        $bodyRegion = Input::optionalString($input, 'body_region', 64);
        $prep       = Input::optionalString($input, 'preparation', 1000);
        $price      = (int) Input::money($input, 'price');

        $branch = $context->branchFilterFor('radiology');

        if ($this->radiology->findModalityByCode($code, $branch) !== null) {
            throw Input::refuse('code', 'Another modality on this branch already uses this code.');
        }

        $id = $this->work->write($context, 'Adding an imaging modality', function (WriteStamp $stamp) use ($context, $name, $code, $type, $bodyRegion, $prep, $price): string {
            $serviceId = Uuid::v4()->value;

            // The price and the name. service_type tags the row so the admin's
            // Services list shows it as imaging rather than an unlabelled fee.
            $this->catalog->insert(CatalogKind::Service, [
                'id'           => $serviceId,
                'name'         => $name,
                'service_type' => 'imaging',
                'price'        => $price,
                'is_active'    => 1,
            ], $stamp);

            $this->recordPriceIfChanged($context, $serviceId, 0, $price, $stamp);

            $id = Uuid::v4()->value;

            $this->radiology->insertModality([
                'id'            => $id,
                'service_id'    => $serviceId,
                'code'          => $code,
                'modality_type' => $type->value,
                'body_region'   => $bodyRegion,
                'preparation'   => $prep,
                'is_active'     => 1,
            ], $stamp);

            return $id;
        });

        $this->audit->record(
            $context->branchId, $context->userId, $context->username, 'imaging.modality_created',
            'imaging_modality', $id, ['code' => $code, 'name' => $name],
            $context->ip, $this->work->stampedNow(),
        );

        return $this->requireModality($context, $id);
    }

    public function updateModality(HospitalContext $context, string $id, array $input): array
    {
        $context->assertCan('radiology', AccessLevel::All);

        $before = $this->requireModality($context, $id);

        $serviceColumns = [];
        $modalityColumns = [];

        if (\array_key_exists('name', $input)) {
            $serviceColumns['name'] = Input::string($input, 'name', 160);
        }

        if (\array_key_exists('price', $input)) {
            $serviceColumns['price'] = (int) Input::money($input, 'price');
        }

        if (\array_key_exists('code', $input)) {
            $code = strtoupper(Input::string($input, 'code', 16));
            $clash = $this->radiology->findModalityByCode($code, $context->branchFilterFor('radiology'));

            if ($clash !== null && (string) $clash['id'] !== $id) {
                throw Input::refuse('code', 'Another modality on this branch already uses this code.');
            }

            $modalityColumns['code'] = $code;
        }

        if (\array_key_exists('modality_type', $input)) {
            $modalityColumns['modality_type'] = ImagingModalityType::parse(
                Input::oneOf($input, 'modality_type', ImagingModalityType::values()),
            )->value;
        }

        if (\array_key_exists('body_region', $input)) {
            $modalityColumns['body_region'] = Input::optionalString($input, 'body_region', 64);
        }

        if (\array_key_exists('preparation', $input)) {
            $modalityColumns['preparation'] = Input::optionalString($input, 'preparation', 1000);
        }

        if ($serviceColumns === [] && $modalityColumns === []) {
            return $before;
        }

        $this->work->write($context, 'Editing an imaging modality', function (WriteStamp $stamp) use ($context, $id, $before, $serviceColumns, $modalityColumns): void {
            if ($serviceColumns !== []) {
                $this->catalog->update(CatalogKind::Service, (string) $before['service_id'], $serviceColumns, $stamp);

                if (\array_key_exists('price', $serviceColumns)) {
                    $this->recordPriceIfChanged(
                        $context,
                        (string) $before['service_id'],
                        (int) $before['price'],
                        (int) $serviceColumns['price'],
                        $stamp,
                    );
                }
            }

            if ($modalityColumns !== []) {
                $this->radiology->updateModality($id, $modalityColumns, $stamp);
            }
        });

        $this->audit->record(
            $context->branchId, $context->userId, $context->username, 'imaging.modality_updated',
            'imaging_modality', $id, ['fields' => array_keys($serviceColumns + $modalityColumns)],
            $context->ip, $this->work->stampedNow(),
        );

        return $this->requireModality($context, $id);
    }

    public function setModalityActive(HospitalContext $context, string $id, bool $active, array $input): array
    {
        $context->assertCan('radiology', AccessLevel::All);

        $modality = $this->requireModality($context, $id);
        $reason   = $active ? null : Input::reason($input);

        $this->work->write($context, 'Changing an imaging modality', function (WriteStamp $stamp) use ($id, $modality, $active): void {
            $this->radiology->updateModality($id, ['is_active' => $active ? 1 : 0], $stamp);

            // The same switch on the catalogue row, so the study leaves every
            // price list, not only this one.
            $this->catalog->setActive(CatalogKind::Service, (string) $modality['service_id'], $active, $stamp);
        });

        $this->audit->record(
            $context->branchId, $context->userId, $context->username,
            $active ? 'imaging.modality_activated' : 'imaging.modality_deactivated',
            'imaging_modality', $id, ['reason' => $reason, 'code' => $modality['code']],
            $context->ip, $this->work->stampedNow(),
        );

        return $this->requireModality($context, $id);
    }

    // ── Requests ─────────────────────────────────────────────────────────────

    public function listOrders(HospitalContext $context, array $filters): array
    {
        $context->assertCan('radiology', AccessLevel::View);

        $paging = Input::paging($filters);
        $from   = Input::date($filters, 'from', required: false);
        $to     = Input::date($filters, 'to', required: false);

        if ($from !== null && $to !== null && $to < $from) {
            throw Input::refuse('to', 'The end of the range is before its start.');
        }

        $status  = trim((string) ($filters['status'] ?? ''));
        $urgency = trim((string) ($filters['urgency'] ?? ''));

        $result = $this->radiology->listOrders(
            $context->branchFilterFor('radiology'),
            [
                'status'      => $status === '' ? null : ImagingStatus::parse($status)->value,
                'urgency'     => $urgency === '' ? null : ImagingUrgency::parse($urgency)->value,
                'modality_id' => Input::optionalUuid($filters, 'modality_id'),
                'patient_id'  => Input::optionalUuid($filters, 'patient_id'),
                'from'        => $from === null ? null : $from . ' 00:00:00',
                'until'       => $to === null ? null : $this->nextDay($to) . ' 00:00:00',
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

    public function showOrder(HospitalContext $context, string $id): array
    {
        $context->assertCan('radiology', AccessLevel::View);

        return $this->requestView($this->requireOrder($context, $id));
    }

    public function worklist(HospitalContext $context): array
    {
        $context->assertCan('radiology', AccessLevel::View);

        $today = $this->work->today();

        return $this->radiology->worklistFor(
            $context->branchFilterFor('radiology'),
            $this->nextDay($today) . ' 00:00:00',
        );
    }

    public function raise(HospitalContext $context, string $visitId, array $input): array
    {
        $context->assertCan('radiology', AccessLevel::Create);

        $row   = $this->requireVisit($context, $visitId);
        $visit = Visit::reconstitute($row);
        $visit->assertOpen('Requesting an imaging study');

        $modality = $this->requireModality($context, Input::uuid($input, 'modality_id'));

        if (!$modality['is_active']) {
            throw Input::refuse('modality_id', 'That modality is switched off. Choose another, or ask for it to be switched back on.');
        }

        // The field the rest of this feature exists to make mandatory.
        $indication = Input::string($input, 'clinical_indication', 500);
        $urgency    = ImagingUrgency::parse(Input::oneOf($input, 'urgency', ImagingUrgency::values(), ImagingUrgency::Routine->value));

        // Generated out here so the audit line below can name the request it
        // is about, without reading it back from the table.
        $orderId = Uuid::v4()->value;

        $this->work->write($context, 'Requesting an imaging study', function (WriteStamp $stamp) use ($context, $orderId, $visitId, $row, $modality, $indication, $urgency): void {
            $this->radiology->insertOrder([
                'id'                  => $orderId,
                'visit_id'            => $visitId,
                'patient_id'          => (string) $row['patient_id'],
                'modality_id'         => (string) $modality['id'],
                'study_name'          => (string) $modality['name'],
                'modality_type'       => (string) $modality['modality_type'],
                'clinical_indication' => $indication,
                'urgency'             => $urgency->value,
                'status'              => ImagingStatus::Requested->value,
                'requested_by'        => $context->userId === '' ? null : $context->userId,
                'requested_at'        => $stamp->at,
            ], $stamp);

            // Charged when it is requested, not when it is performed: the same
            // rule the lab follows (4.1 step 4). The source is the request, so a
            // double-submitted form charges once.
            $line = ChargeLine::of(
                type:        BillItemType::Service,
                itemId:      (string) $modality['service_id'],
                description: (string) $modality['name'],
                quantity:    1,
                unitPrice:   Money::of((int) $modality['price']),
                sourceId:    $orderId,
            );

            $this->billing->charge($context, $stamp, $visitId, [$line]);
        });

        $this->audit->record(
            $context->branchId, $context->userId, $context->username, 'imaging.requested',
            'imaging_order', $orderId, ['study' => $modality['name'], 'urgency' => $urgency->value],
            $context->ip, $this->work->stampedNow(),
        );

        return $this->requestView($this->requireOrder($context, $orderId));
    }

    public function reschedule(HospitalContext $context, string $id, array $input): array
    {
        $context->assertCan('radiology', AccessLevel::All);

        $order = $this->requireOrder($context, $id);
        $this->requirePending($order);

        $date = Input::date($input, 'scheduled_date');

        $this->work->write($context, 'Scheduling an imaging study', function (WriteStamp $stamp) use ($id, $date): void {
            // A date, not a time: Input has no datetime helper, so a study is
            // booked for a day. See the report on this table.
            $this->radiology->updateOrder($id, [
                'status'       => ImagingStatus::Scheduled->value,
                'scheduled_at' => $date . ' 00:00:00',
            ], $stamp);
        });

        return $this->requestView($this->requireOrder($context, $id));
    }

    public function cancel(HospitalContext $context, string $id, array $input): array
    {
        $context->assertCan('radiology', AccessLevel::All);

        $order  = $this->requireOrder($context, $id);
        $this->requirePending($order);
        $reason = Input::reason($input);

        $this->assertNotCharged($context, $order);

        $this->work->write($context, 'Cancelling an imaging study', function (WriteStamp $stamp) use ($context, $id, $reason): void {
            $this->radiology->updateOrder($id, [
                'status'        => ImagingStatus::Cancelled->value,
                'cancelled_by'  => $context->userId === '' ? null : $context->userId,
                'cancelled_at'  => $stamp->at,
                'cancel_reason' => $reason,
            ], $stamp);
        });

        $this->audit->record(
            $context->branchId, $context->userId, $context->username, 'imaging.cancelled',
            'imaging_order', $id, ['reason' => $reason],
            $context->ip, $this->work->stampedNow(),
        );

        return $this->requestView($this->requireOrder($context, $id));
    }

    public function voidOrder(HospitalContext $context, string $id, array $input): void
    {
        $context->assertCan('radiology', AccessLevel::All);

        $order  = $this->requireOrder($context, $id);
        $reason = Input::reason($input);

        if (!\in_array($order['status'], [ImagingStatus::Requested->value, ImagingStatus::Scheduled->value, ImagingStatus::Cancelled->value], true)) {
            throw new \DomainException(
                'This study has been performed and stays on record. A mistake in its report is corrected by amending the report.',
            );
        }

        $this->assertNotCharged($context, $order);

        $this->work->write($context, 'Voiding an imaging study', function (WriteStamp $stamp) use ($id, $reason): void {
            $this->radiology->voidOrder($id, $reason, $stamp);
        });

        $this->audit->record(
            $context->branchId, $context->userId, $context->username, 'imaging.voided',
            'imaging_order', $id, ['reason' => $reason],
            $context->ip, $this->work->stampedNow(),
        );
    }

    public function perform(HospitalContext $context, string $id, array $input): array
    {
        $context->assertCan('radiology', AccessLevel::All);

        $order = $this->requireOrder($context, $id);
        $this->requirePending($order);

        $notes = Input::optionalString($input, 'notes', 500);

        $this->work->write($context, 'Recording an imaging study as performed', function (WriteStamp $stamp) use ($context, $id, $notes): void {
            $columns = [
                'status'       => ImagingStatus::Performed->value,
                'performed_by' => $context->userId === '' ? null : $context->userId,
                'performed_at' => $stamp->at,
            ];

            if ($notes !== null) {
                $columns['notes'] = $notes;
            }

            $this->radiology->updateOrder($id, $columns, $stamp);
        });

        $this->audit->record(
            $context->branchId, $context->userId, $context->username, 'imaging.performed',
            'imaging_order', $id, ['study' => $order['study_name']],
            $context->ip, $this->work->stampedNow(),
        );

        return $this->requestView($this->requireOrder($context, $id));
    }

    public function report(HospitalContext $context, string $id, array $input): array
    {
        $context->assertCan('radiology', AccessLevel::All);

        $order = $this->requireOrder($context, $id);

        if ($order['status'] === ImagingStatus::Reported->value) {
            throw new \DomainException('This study already has a report. Correct it with an amendment instead.');
        }

        if ($order['status'] !== ImagingStatus::Performed->value) {
            throw new \DomainException('The study has to be performed before it can be reported.');
        }

        $findings       = Input::string($input, 'findings', 4000);
        $impression     = Input::string($input, 'impression', 4000);
        $recommendation = Input::optionalString($input, 'recommendation', 2000);

        $this->work->write($context, 'Writing an imaging report', function (WriteStamp $stamp) use ($context, $id, $findings, $impression, $recommendation): void {
            $this->radiology->insertReport([
                'id'             => Uuid::v4()->value,
                'order_id'       => $id,
                'version'        => 1,
                'findings'       => $findings,
                'impression'     => $impression,
                'recommendation' => $recommendation,
                'reported_by'    => $context->userId === '' ? null : $context->userId,
                'reported_at'    => $stamp->at,
            ], $stamp);

            $this->radiology->updateOrder($id, ['status' => ImagingStatus::Reported->value], $stamp);
        });

        $this->audit->record(
            $context->branchId, $context->userId, $context->username, 'imaging.reported',
            'imaging_order', $id, ['study' => $order['study_name']],
            $context->ip, $this->work->stampedNow(),
        );

        return $this->requestView($this->requireOrder($context, $id));
    }

    public function amendReport(HospitalContext $context, string $id, array $input): array
    {
        $context->assertCan('radiology', AccessLevel::All);

        $order = $this->requireOrder($context, $id);

        if ($order['status'] !== ImagingStatus::Reported->value) {
            throw new \DomainException('Only a reported study can be amended. A study not yet reported is written, not amended.');
        }

        $current = $this->radiology->currentReportFor($id);

        if ($current === null) {
            throw new ServiceException(
                'The report for that study could not be found.',
                layer: 'service.hospital.radiology',
                context: ['id' => $id],
                code: 404,
            );
        }

        $reason         = Input::reason($input);
        $findings       = Input::string($input, 'findings', 4000);
        $impression     = Input::string($input, 'impression', 4000);
        $recommendation = Input::optionalString($input, 'recommendation', 2000);

        $this->work->write($context, 'Amending an imaging report', function (WriteStamp $stamp) use ($context, $id, $current, $reason, $findings, $impression, $recommendation): void {
            // Superseded, never overwritten: the old version stays, voided and
            // readable. The void reason is fixed text; the reason for the change
            // is on the new version, where a reader of the trail will look.
            $this->radiology->voidReportsOf($id, 'Superseded by an amendment', $stamp);

            $this->radiology->insertReport([
                'id'                => Uuid::v4()->value,
                'order_id'          => $id,
                'version'           => ((int) $current['version']) + 1,
                'findings'          => $findings,
                'impression'        => $impression,
                'recommendation'    => $recommendation,
                'amendment_reason'  => $reason,
                'reported_by'       => $context->userId === '' ? null : $context->userId,
                'reported_at'       => $stamp->at,
            ], $stamp);
        });

        $this->audit->record(
            $context->branchId, $context->userId, $context->username, 'imaging.report_amended',
            'imaging_order', $id, ['reason' => $reason, 'version' => ((int) $current['version']) + 1],
            $context->ip, $this->work->stampedNow(),
        );

        return $this->requestView($this->requireOrder($context, $id));
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    /**
     * The request with its current report and the full report trail.
     *
     * @param  array<string, mixed> $order
     * @return array{order: array<string, mixed>, report: ?array<string, mixed>, reports: list<array<string, mixed>>}
     */
    private function requestView(array $order): array
    {
        $id = (string) $order['id'];

        return [
            'order'   => $order,
            'report'  => $this->radiology->currentReportFor($id),
            'reports' => $this->radiology->reportHistory($id),
        ];
    }

    /** @param array<string, mixed> $order */
    private function requirePending(array $order): void
    {
        $status = ImagingStatus::parse((string) $order['status']);

        if (!$status->isPending()) {
            throw new \DomainException(sprintf('This study has already been %s.', $status->value));
        }
    }

    /**
     * Refuses while the request's charge is still live on the visit's bill.
     * See the class note: there is no withdrawal to call yet.
     *
     * @param array<string, mixed> $order
     */
    private function assertNotCharged(HospitalContext $context, array $order): void
    {
        $bill = $this->bills->findForVisit((string) $order['visit_id'], $context->branchFilterFor('radiology'));

        if ($bill !== null && $this->bills->hasChargeFor((string) $bill['id'], (string) $order['id'])) {
            throw new \DomainException(
                'This study is still charged on the visit\'s bill, so it cannot be cancelled or voided yet. '
                . 'Its charge has to be taken off the bill first.',
            );
        }
    }

    /**
     * FR-6.5's price history, written inside the caller's transaction. The same
     * rule the catalogue follows: a change is recorded, an unchanged value is not.
     */
    private function recordPriceIfChanged(HospitalContext $context, string $serviceId, int $old, int $new, WriteStamp $stamp): void
    {
        if ($old === $new) {
            return;
        }

        $this->catalog->recordPriceChange([
            'id'         => Uuid::v4()->value,
            'catalog'    => CatalogKind::Service->value,
            'item_id'    => $serviceId,
            'field'      => 'price',
            'old_price'  => $old,
            'new_price'  => $new,
            'reason'     => null,
            'changed_at' => $stamp->at,
            'changed_by' => $context->userId === '' ? null : $context->userId,
        ], $stamp);
    }

    /** @return array<string, mixed> */
    private function requireModality(HospitalContext $context, string $id): array
    {
        $modality = $this->radiology->findModality($id, $context->branchFilterFor('radiology'));

        if ($modality === null) {
            throw new ServiceException(
                'That imaging modality was not found.',
                layer:   'service.hospital.radiology',
                context: ['id' => $id],
                code:    404,
            );
        }

        return $modality;
    }

    /** @return array<string, mixed> */
    private function requireOrder(HospitalContext $context, string $id): array
    {
        $order = $this->radiology->findOrder($id, $context->branchFilterFor('radiology'));

        if ($order === null) {
            throw new ServiceException(
                'That imaging request was not found.',
                layer:   'service.hospital.radiology',
                context: ['id' => $id],
                code:    404,
            );
        }

        return $order;
    }

    /** @return array<string, mixed> */
    private function requireVisit(HospitalContext $context, string $visitId): array
    {
        $row = $this->visits->find($visitId, $context->branchFilterFor('radiology'));

        if ($row === null) {
            throw new ServiceException(
                'That visit was not found.',
                layer:   'service.hospital.radiology',
                context: ['visit_id' => $visitId],
                code:    404,
            );
        }

        return $row;
    }

    private function nextDay(string $date): string
    {
        return (new \DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d');
    }
}
