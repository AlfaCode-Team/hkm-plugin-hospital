<?php

declare(strict_types=1);

namespace Plugins\Hospital\Application\Services;

use Plugins\Hospital\API\Contracts\AssetServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Application\Context\WriteStamp;
use Plugins\Hospital\Application\Support\AuditTrail;
use Plugins\Hospital\Application\Support\Input;
use Plugins\Hospital\Application\Support\UnitOfWork;
use Plugins\Hospital\Domain\ValueObjects\AccessLevel;
use Plugins\Hospital\Domain\ValueObjects\Uuid;
use Plugins\Hospital\Infrastructure\Persistence\AssetRepository;
use Plugins\Hospital\Infrastructure\Persistence\ProcurementRepository;
use Plugins\Hospital\Infrastructure\Persistence\SequenceRepository;

/**
 * The asset register and the service schedule.
 *
 * `next_service_on` is recomputed in the SAME transaction that records a
 * service, from either the engineer's own stated next-due date or the asset's
 * interval. Doing it anywhere else — a nightly job, a read-time calculation —
 * would mean the service-due list and the service history could disagree, and
 * the list is what somebody acts on.
 */
final readonly class AssetService implements AssetServiceContract
{
    public function __construct(
        private AssetRepository $assets,
        private ProcurementRepository $procurement,
        private SequenceRepository $sequences,
        private AuditTrail $audit,
        private UnitOfWork $work,
    ) {
    }

    public function assets(HospitalContext $context, array $filters): array
    {
        $context->assertCan('assets', AccessLevel::View);

        $paging = Input::paging($filters);
        $page   = $this->assets->search($context->branchFilterFor('assets'), [
            'status'      => Input::optionalString($filters, 'status', 16),
            'category'    => Input::optionalString($filters, 'category', 64),
            'assigned_to' => Input::optionalUuid($filters, 'assigned_to'),
            'q'           => Input::optionalString($filters, 'q', 120),
            'due_by'      => Input::date($filters, 'due_by', required: false),
        ], $paging['perPage'], $paging['offset']);

        return ['data' => $page['data'], 'page' => $paging['page'],
                'perPage' => $paging['perPage'], 'total' => $page['total'], 'value' => $page['value']];
    }

    public function show(HospitalContext $context, string $assetId): array
    {
        $context->assertCan('assets', AccessLevel::View);

        return [
            'asset'    => $this->require($context, $assetId),
            'services' => $this->assets->servicesOf($assetId, 50, 0),
        ];
    }

    public function register(HospitalContext $context, array $input): array
    {
        $context->assertCan('assets', AccessLevel::All);

        $branch   = $context->branchFilterFor('assets');
        $vendorId = Input::optionalUuid($input, 'vendor_id');

        if ($vendorId !== null && $this->procurement->vendor($vendorId, $branch) === null) {
            throw Input::refuse('vendor_id', 'That vendor was not found.');
        }

        $interval     = (int) (Input::int($input, 'service_interval_days', min: 0, max: 3650, required: false) ?? 0);
        $purchasedOn  = Input::date($input, 'purchased_on', required: false);
        $id           = Uuid::v4()->value;

        $columns = [
            'id'                    => $id,
            'name'                  => Input::string($input, 'name', 200),
            'category'              => Input::optionalString($input, 'category', 64),
            'serial_no'             => Input::optionalString($input, 'serial_no', 120),
            'location'              => Input::optionalString($input, 'location', 160),
            'vendor_id'             => $vendorId,
            'purchased_on'          => $purchasedOn,
            'purchase_cost'         => Input::money($input, 'purchase_cost', required: false) ?? 0,
            'warranty_until'        => Input::date($input, 'warranty_until', required: false),
            'status'                => Input::oneOf($input, 'status',
                ['in_service', 'under_repair', 'retired', 'lost'], default: 'in_service'),
            'assigned_to'           => Input::optionalUuid($input, 'assigned_to'),
            'service_interval_days' => $interval,
            // From the purchase date when there is one, so a new machine
            // appears on the service list without anybody having to service it
            // first to get it there.
            'next_service_on'       => $interval > 0 && $purchasedOn !== null
                ? (new \DateTimeImmutable($purchasedOn))->modify('+' . $interval . ' days')->format('Y-m-d')
                : null,
            'notes'                 => Input::optionalString($input, 'notes', 2000),
        ];

        $this->work->write($context, 'Registering an asset', function (WriteStamp $stamp) use ($context, $id, $columns): void {
            $this->assets->insert([
                'asset_no' => $this->sequences->nextNumber(
                    (string) $context->branchId, $context->branchCode, 'asset', $stamp->at,
                ),
            ] + $columns, $stamp);
        });

        $this->log($context, 'asset.registered', $id, ['name' => $columns['name']]);

        return $this->show($context, $id);
    }

    public function update(HospitalContext $context, string $assetId, array $input): array
    {
        $context->assertCan('assets', AccessLevel::All);

        $asset   = $this->require($context, $assetId);
        $columns = [];

        foreach ([
            'name' => 200, 'category' => 64, 'serial_no' => 120,
            'location' => 160, 'notes' => 2000,
        ] as $column => $max) {
            if (\array_key_exists($column, $input)) {
                $columns[$column] = Input::optionalString($input, $column, $max);
            }
        }

        foreach (['purchased_on', 'warranty_until'] as $column) {
            if (\array_key_exists($column, $input)) {
                $columns[$column] = Input::date($input, $column, required: false);
            }
        }

        if (\array_key_exists('purchase_cost', $input)) {
            $columns['purchase_cost'] = Input::money($input, 'purchase_cost', required: false) ?? 0;
        }

        if (\array_key_exists('status', $input)) {
            $columns['status'] = Input::oneOf($input, 'status',
                ['in_service', 'under_repair', 'retired', 'lost']);
        }

        if (\array_key_exists('assigned_to', $input)) {
            $columns['assigned_to'] = Input::optionalUuid($input, 'assigned_to');
        }

        if (\array_key_exists('service_interval_days', $input)) {
            $interval = (int) (Input::int($input, 'service_interval_days', min: 0, max: 3650, required: false) ?? 0);
            $columns['service_interval_days'] = $interval;

            // A schedule turned off takes the due date with it, or the asset
            // sits on the due list for ever with nothing to service it on.
            if ($interval === 0) {
                $columns['next_service_on'] = null;
            }
        }

        if ($columns !== []) {
            $this->work->write($context, 'Updating an asset', function (WriteStamp $stamp) use ($assetId, $columns): void {
                $this->assets->update($assetId, $columns, $stamp);
            });

            $this->log($context, 'asset.updated', $assetId, array_keys($columns));
        }

        return $this->show($context, $assetId);
    }

    public function recordService(HospitalContext $context, string $assetId, array $input): array
    {
        $context->assertCan('assets', AccessLevel::Create);

        $asset      = $this->require($context, $assetId);
        $performed  = Input::date($input, 'performed_on', required: false) ?? $this->work->today();
        $interval   = (int) $asset['service_interval_days'];

        // The engineer's own date wins. They have just looked at the machine
        // and the interval is a default somebody typed when it was bought.
        $nextDue = Input::date($input, 'next_due_on', required: false)
            ?? ($interval > 0
                ? (new \DateTimeImmutable($performed))->modify('+' . $interval . ' days')->format('Y-m-d')
                : null);

        $id = Uuid::v4()->value;

        $this->work->write($context, 'Recording a service', function (WriteStamp $stamp) use (
            $context, $id, $asset, $assetId, $performed, $nextDue, $input
        ): void {
            $this->assets->insertService([
                'id'           => $id,
                'asset_id'     => $assetId,
                'service_type' => Input::oneOf($input, 'service_type',
                    ['routine', 'repair', 'calibration', 'inspection'], default: 'routine'),
                'performed_on' => $performed,
                'performed_by' => $context->userId === '' ? null : $context->userId,
                'provider'     => Input::optionalString($input, 'provider', 160),
                'cost'         => Input::money($input, 'cost', required: false) ?? 0,
                'notes'        => Input::optionalString($input, 'notes', 2000),
                'next_due_on'  => $nextDue,
            ], $stamp);

            // IN THE SAME TRANSACTION. A nightly job or a read-time
            // calculation would let the due list and the service history
            // disagree, and the list is what somebody acts on.
            $this->assets->update($assetId, [
                'next_service_on' => $nextDue,
                // A machine that has just been serviced is back in service,
                // unless it was retired or lost — those are not fixed by an
                // engineer's visit.
                'status'          => \in_array((string) $asset['status'], ['retired', 'lost'], true)
                    ? (string) $asset['status']
                    : 'in_service',
            ], $stamp);
        });

        $this->log($context, 'asset.serviced', $assetId, ['performed_on' => $performed, 'next_due' => $nextDue]);

        return $this->show($context, $assetId);
    }

    public function dueForService(HospitalContext $context, array $filters): array
    {
        $context->assertCan('assets', AccessLevel::View);

        // Everything due within a fortnight by default, so a service is
        // arranged before the machine stops rather than after.
        $within = (int) (Input::int($filters, 'within_days', min: 0, max: 365, required: false) ?? 14);

        return $this->assets($context, $filters + [
            'due_by' => $this->work->now()->modify('+' . $within . ' days')->format('Y-m-d'),
        ]);
    }

    /** @return array<string, mixed> */
    private function require(HospitalContext $context, string $assetId): array
    {
        $asset = $this->assets->find($assetId, $context->branchFilterFor('assets'));

        if ($asset === null) {
            throw Input::refuse('asset_id', 'That asset was not found.');
        }

        return $asset;
    }

    /** @param array<string, mixed> $details */
    private function log(HospitalContext $context, string $action, string $id, array $details): void
    {
        $this->audit->record(
            $context->branchId, $context->userId, $context->username, $action,
            'asset', $id, $details, $context->ip, $this->work->stampedNow(),
        );
    }
}
