<?php

declare(strict_types=1);

namespace Plugins\Hospital\Application\Services;

use Plugins\Hospital\API\Contracts\ProcurementServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Application\Context\WriteStamp;
use Plugins\Hospital\Application\Support\AuditTrail;
use Plugins\Hospital\Application\Support\Input;
use Plugins\Hospital\Application\Support\UnitOfWork;
use Plugins\Hospital\Domain\Services\BatchPicker;
use Plugins\Hospital\Domain\Services\CountVariance;
use Plugins\Hospital\Domain\ValueObjects\AccessLevel;
use Plugins\Hospital\Domain\ValueObjects\CatalogKind;
use Plugins\Hospital\Domain\ValueObjects\PurchaseOrderStatus;
use Plugins\Hospital\Domain\ValueObjects\StockMovementType;
use Plugins\Hospital\Domain\ValueObjects\TransferStatus;
use Plugins\Hospital\Domain\ValueObjects\Uuid;
use Plugins\Hospital\Infrastructure\Persistence\CatalogRepository;
use Plugins\Hospital\Infrastructure\Persistence\ProcurementRepository;
use Plugins\Hospital\Infrastructure\Persistence\SequenceRepository;
use Plugins\Hospital\Infrastructure\Persistence\StockRepository;

/**
 * Buying stock, keeping it in more than one place, and counting it.
 *
 * HOW A TRANSFER MOVES STOCK, AND WHY IT IS TWO SIGNED ADJUSTMENTS
 * ----------------------------------------------------------------
 * Dispatching writes a NEGATIVE `adjust` at the sending store and
 * acknowledging writes a POSITIVE one at the receiving store. That is not a
 * workaround for a missing movement type — it is the only shape that is right
 * at both scales:
 *
 *   • per store, the two legs move the stock from one to the other;
 *   • hospital-wide, they SUM TO ZERO, which is correct, because nothing
 *     entered or left the building.
 *
 * A dedicated `transfer` type would fall into the `ELSE ABS(quantity)` branch
 * of every stock aggregate in this module and count the outbound leg as a
 * delivery — so a box moved to a ward would double the hospital's stock of it.
 *
 * The two legs are also deliberately NOT written together. Stock leaves at
 * dispatch and arrives at acknowledgement, and in between it is genuinely in
 * neither store — it is on a trolley. That gap is the discrepancy the ward
 * reports when eighteen of twenty boxes arrive.
 */
final readonly class ProcurementService implements ProcurementServiceContract
{
    public function __construct(
        private ProcurementRepository $procurement,
        private StockRepository $stock,
        private CatalogRepository $catalog,
        private SequenceRepository $sequences,
        private AuditTrail $audit,
        private UnitOfWork $work,
    ) {
    }

    // ── Vendors ──────────────────────────────────────────────────────────────

    public function vendors(HospitalContext $context, array $filters): array
    {
        $context->assertCan('procurement', AccessLevel::View);

        $paging = Input::paging($filters);
        $page   = $this->procurement->vendors($context->branchFilterFor('procurement'), [
            'active_only' => Input::bool($filters, 'active_only'),
            'q'           => Input::optionalString($filters, 'q', 120),
        ], $paging['perPage'], $paging['offset']);

        return ['data' => $page['data'], 'page' => $paging['page'],
                'perPage' => $paging['perPage'], 'total' => $page['total']];
    }

    public function createVendor(HospitalContext $context, array $input): array
    {
        $context->assertCan('procurement', AccessLevel::All);

        $id = Uuid::v4()->value;

        $columns = [
            'id'                 => $id,
            'code'               => strtoupper(Input::string($input, 'code', 24)),
            'name'               => Input::string($input, 'name', 200),
            'contact_person'     => Input::optionalString($input, 'contact_person', 160),
            'phone'              => Input::optionalString($input, 'phone', 40),
            'email'              => Input::optionalString($input, 'email', 160),
            'address'            => Input::optionalString($input, 'address', 255),
            'tin'                => Input::optionalString($input, 'tin', 40),
            'payment_terms_days' => Input::int($input, 'payment_terms_days', min: 0, max: 365, required: false) ?? 30,
            'bank_name'          => Input::optionalString($input, 'bank_name', 120),
            'bank_account'       => Input::optionalString($input, 'bank_account', 64),
            'is_active'          => 1,
            'notes'              => Input::optionalString($input, 'notes', 2000),
        ];

        $this->work->write($context, 'Creating a vendor', function (WriteStamp $stamp) use ($columns): void {
            $this->procurement->insertVendor($columns, $stamp);
        });

        $this->log($context, 'vendor.created', 'vendor', $id, ['name' => $columns['name']]);

        return $this->requireVendor($context, $id);
    }

    public function updateVendor(HospitalContext $context, string $vendorId, array $input): array
    {
        $context->assertCan('procurement', AccessLevel::All);
        $this->requireVendor($context, $vendorId);

        $columns = [];

        foreach ([
            'name'           => 200, 'contact_person' => 160, 'phone' => 40, 'email' => 160,
            'address'        => 255, 'tin' => 40, 'bank_name' => 120, 'bank_account' => 64,
            'notes'          => 2000,
        ] as $column => $max) {
            if (\array_key_exists($column, $input)) {
                $columns[$column] = Input::optionalString($input, $column, $max);
            }
        }

        if (\array_key_exists('payment_terms_days', $input)) {
            $columns['payment_terms_days'] = Input::int($input, 'payment_terms_days', min: 0, max: 365, required: false) ?? 30;
        }

        if (\array_key_exists('is_active', $input)) {
            $columns['is_active'] = Input::bool($input, 'is_active', true) ? 1 : 0;
        }

        if ($columns !== []) {
            $this->work->write($context, 'Updating a vendor', function (WriteStamp $stamp) use ($vendorId, $columns): void {
                $this->procurement->updateVendor($vendorId, $columns, $stamp);
            });

            $this->log($context, 'vendor.updated', 'vendor', $vendorId, array_keys($columns));
        }

        return $this->requireVendor($context, $vendorId);
    }

    // ── Stores ───────────────────────────────────────────────────────────────

    public function locations(HospitalContext $context, array $filters): array
    {
        $context->assertCan('procurement', AccessLevel::View);

        return $this->procurement->locations(
            $context->branchFilterFor('procurement'),
            Input::bool($filters, 'active_only'),
        );
    }

    public function createLocation(HospitalContext $context, array $input): array
    {
        $context->assertCan('procurement', AccessLevel::All);

        $id        = Uuid::v4()->value;
        $isDefault = Input::bool($input, 'is_default');

        $columns = [
            'id'            => $id,
            'code'          => strtoupper(Input::string($input, 'code', 24)),
            'name'          => Input::string($input, 'name', 120),
            'location_type' => Input::oneOf($input, 'location_type',
                ['main_store', 'pharmacy', 'ward', 'theatre', 'lab'], default: 'main_store'),
            'is_default'    => $isDefault ? 1 : 0,
            'is_active'     => 1,
            'ward_id'       => Input::optionalUuid($input, 'ward_id'),
            'notes'         => Input::optionalString($input, 'notes', 255),
        ];

        $this->work->write($context, 'Creating a store', function (WriteStamp $stamp) use (
            $context, $id, $columns, $isDefault
        ): void {
            $this->procurement->insertLocation($columns, $stamp);

            // EXACTLY ONE DEFAULT. Cleared in the same transaction, so the
            // branch never has two — which would mean the pharmacy sold from
            // whichever store the query happened to return first.
            if ($isDefault) {
                $this->procurement->clearDefaultLocations($context->branchId, $id, $stamp);
            }
        });

        $this->log($context, 'location.created', 'location', $id, ['name' => $columns['name']]);

        return $this->requireLocation($context, $id);
    }

    public function updateLocation(HospitalContext $context, string $locationId, array $input): array
    {
        $context->assertCan('procurement', AccessLevel::All);
        $this->requireLocation($context, $locationId);

        $columns   = [];
        $isDefault = false;

        foreach (['name' => 120, 'notes' => 255] as $column => $max) {
            if (\array_key_exists($column, $input)) {
                $columns[$column] = Input::optionalString($input, $column, $max);
            }
        }

        if (\array_key_exists('location_type', $input)) {
            $columns['location_type'] = Input::oneOf($input, 'location_type',
                ['main_store', 'pharmacy', 'ward', 'theatre', 'lab']);
        }

        if (\array_key_exists('is_active', $input)) {
            $columns['is_active'] = Input::bool($input, 'is_active', true) ? 1 : 0;
        }

        if (\array_key_exists('is_default', $input)) {
            $isDefault = Input::bool($input, 'is_default');
            $columns['is_default'] = $isDefault ? 1 : 0;
        }

        if ($columns !== []) {
            $this->work->write($context, 'Updating a store', function (WriteStamp $stamp) use (
                $context, $locationId, $columns, $isDefault
            ): void {
                $this->procurement->updateLocation($locationId, $columns, $stamp);

                if ($isDefault) {
                    $this->procurement->clearDefaultLocations($context->branchId, $locationId, $stamp);
                }
            });

            $this->log($context, 'location.updated', 'location', $locationId, array_keys($columns));
        }

        return $this->requireLocation($context, $locationId);
    }

    // ── Purchase orders ──────────────────────────────────────────────────────

    public function purchaseOrders(HospitalContext $context, array $filters): array
    {
        $context->assertCan('procurement', AccessLevel::View);

        $paging = Input::paging($filters);
        $page   = $this->procurement->purchaseOrders($context->branchFilterFor('procurement'), [
            'status'      => Input::optionalString($filters, 'status', 16),
            'vendor_id'   => Input::optionalUuid($filters, 'vendor_id'),
            'outstanding' => Input::bool($filters, 'outstanding'),
        ], $paging['perPage'], $paging['offset']);

        return ['data' => $page['data'], 'page' => $paging['page'],
                'perPage' => $paging['perPage'], 'total' => $page['total']];
    }

    public function showPurchaseOrder(HospitalContext $context, string $purchaseOrderId): array
    {
        $context->assertCan('procurement', AccessLevel::View);

        return [
            'order' => $this->requirePurchaseOrder($context, $purchaseOrderId),
            'items' => $this->procurement->purchaseOrderItems($purchaseOrderId),
        ];
    }

    public function createPurchaseOrder(HospitalContext $context, array $input): array
    {
        $context->assertCan('procurement', AccessLevel::Create);

        $branch   = $context->branchFilterFor('procurement');
        $vendorId = Input::uuid($input, 'vendor_id');
        $this->requireVendor($context, $vendorId);

        $lines = $this->orderLines($context, Input::rows($input, 'items', min: 1, max: 200));
        $total = array_sum(array_map(
            static fn(array $l): int => $l['quantity'] * $l['unit_cost'],
            $lines,
        ));

        $locationId = Input::optionalUuid($input, 'location_id')
            ?? ($this->procurement->defaultLocation($branch)['id'] ?? null);

        $id = Uuid::v4()->value;

        $this->work->write($context, 'Raising a purchase order', function (WriteStamp $stamp) use (
            $context, $id, $vendorId, $locationId, $lines, $total, $input
        ): void {
            $this->procurement->insertPurchaseOrder([
                'id'            => $id,
                'po_no'         => $this->sequences->nextNumber(
                    (string) $context->branchId, $context->branchCode, 'purchase_order', $stamp->at,
                ),
                'vendor_id'     => $vendorId,
                'location_id'   => $locationId === null ? null : (string) $locationId,
                'ordered_on'    => Input::date($input, 'ordered_on', required: false) ?? $stamp->date(),
                'expected_on'   => Input::date($input, 'expected_on', required: false),
                'status'        => PurchaseOrderStatus::Draft->value,
                'total_amount'  => $total,
                'approved_by'   => null,
                'approved_at'   => null,
                'cancelled_at'  => null,
                'cancel_reason' => null,
                'notes'         => Input::optionalString($input, 'notes', 2000),
            ], $stamp);

            foreach ($lines as $line) {
                $this->procurement->insertPurchaseOrderItem([
                    'id'                => Uuid::v4()->value,
                    'purchase_order_id' => $id,
                    'medicine_id'       => $line['medicine_id'],
                    'medicine_name'     => $line['medicine_name'],
                    'quantity'          => $line['quantity'],
                    'received_quantity' => 0,
                    'unit_cost'         => $line['unit_cost'],
                    'notes'             => $line['notes'],
                ], $stamp);
            }
        });

        $this->log($context, 'purchase_order.created', 'purchase_order', $id, [
            'vendor_id' => $vendorId, 'lines' => \count($lines), 'total' => $total,
        ]);

        return $this->showPurchaseOrder($context, $id);
    }

    public function updatePurchaseOrder(HospitalContext $context, string $purchaseOrderId, array $input): array
    {
        $context->assertCan('procurement', AccessLevel::Create);

        $order = $this->requirePurchaseOrder($context, $purchaseOrderId);

        if (!PurchaseOrderStatus::parse((string) $order['status'])->isEditable()) {
            throw Input::refuse('order', 'Only a draft order can be changed. Cancel it and raise another.');
        }

        $columns = [];

        foreach (['expected_on' => true, 'ordered_on' => true] as $column => $_) {
            if (\array_key_exists($column, $input)) {
                $columns[$column] = Input::date($input, $column, required: false);
            }
        }

        if (\array_key_exists('notes', $input)) {
            $columns['notes'] = Input::optionalString($input, 'notes', 2000);
        }

        if ($columns !== []) {
            $this->work->write($context, 'Updating a purchase order', function (WriteStamp $stamp) use (
                $purchaseOrderId, $columns
            ): void {
                $this->procurement->updatePurchaseOrder($purchaseOrderId, $columns, $stamp);
            });
        }

        return $this->showPurchaseOrder($context, $purchaseOrderId);
    }

    public function submitPurchaseOrder(HospitalContext $context, string $purchaseOrderId, array $input): array
    {
        $context->assertCan('procurement', AccessLevel::Create);

        $order = $this->requirePurchaseOrder($context, $purchaseOrderId);

        if (!PurchaseOrderStatus::parse((string) $order['status'])->isEditable()) {
            throw Input::refuse('order', 'That order has already been sent for approval.');
        }

        $this->work->write($context, 'Submitting a purchase order', function (WriteStamp $stamp) use ($purchaseOrderId): void {
            $this->procurement->updatePurchaseOrder($purchaseOrderId, [
                'status' => PurchaseOrderStatus::Submitted->value,
            ], $stamp);
        });

        $this->log($context, 'purchase_order.submitted', 'purchase_order', $purchaseOrderId, []);

        return $this->showPurchaseOrder($context, $purchaseOrderId);
    }

    public function approvePurchaseOrder(HospitalContext $context, string $purchaseOrderId, array $input): array
    {
        // ALL, not Create: approving an order is agreeing to spend the
        // hospital's money, and the person who raised it must not be the only
        // one who has seen it.
        $context->assertCan('procurement', AccessLevel::All);

        $order  = $this->requirePurchaseOrder($context, $purchaseOrderId);
        $status = PurchaseOrderStatus::parse((string) $order['status']);

        if ($status !== PurchaseOrderStatus::Submitted && $status !== PurchaseOrderStatus::Draft) {
            throw Input::refuse('order', 'That order is not waiting for approval.');
        }

        $this->work->write($context, 'Approving a purchase order', function (WriteStamp $stamp) use (
            $context, $purchaseOrderId
        ): void {
            $this->procurement->updatePurchaseOrder($purchaseOrderId, [
                'status'      => PurchaseOrderStatus::Approved->value,
                'approved_by' => $context->userId === '' ? null : $context->userId,
                'approved_at' => $stamp->at,
            ], $stamp);
        });

        $this->log($context, 'purchase_order.approved', 'purchase_order', $purchaseOrderId, [
            'total' => (int) $order['total_amount'],
        ]);

        return $this->showPurchaseOrder($context, $purchaseOrderId);
    }

    public function receiveDelivery(HospitalContext $context, string $purchaseOrderId, array $input): array
    {
        $context->assertCan('procurement', AccessLevel::Create);

        $branch = $context->branchFilterFor('procurement');
        $order  = $this->requirePurchaseOrder($context, $purchaseOrderId);

        if (!PurchaseOrderStatus::parse((string) $order['status'])->acceptsDeliveries()) {
            throw Input::refuse('order', sprintf(
                'That order is "%s" — a delivery can only be booked against an approved one.',
                PurchaseOrderStatus::parse((string) $order['status'])->label(),
            ));
        }

        $items      = array_column($this->procurement->purchaseOrderItems($purchaseOrderId), null, 'id');
        $rows       = Input::rows($input, 'items', min: 1, max: 200);
        $locationId = Input::optionalUuid($input, 'location_id')
            ?? ($order['location_id'] === null ? null : (string) $order['location_id'])
            ?? ($this->procurement->defaultLocation($branch)['id'] ?? null);

        $deliveries = [];

        foreach ($rows as $row) {
            $itemId = Input::uuid($row, 'item_id');
            $item   = $items[$itemId] ?? null;

            if ($item === null) {
                throw Input::refuse('item_id', 'That line is not on this order.');
            }

            $quantity = (int) Input::int($row, 'quantity', min: 1, max: 10_000_000);
            $already  = (int) $item['received_quantity'];
            $ordered  = (int) $item['quantity'];

            // Over-delivery is refused rather than absorbed: a supplier who
            // sent more than was ordered has sent somebody else's stock, and
            // booking it in makes it the hospital's problem to pay for.
            if ($already + $quantity > $ordered) {
                throw Input::refuse('quantity', sprintf(
                    '%s: %d ordered, %d already delivered. %d more is too many.',
                    (string) $item['medicine_name'], $ordered, $already, $quantity,
                ));
            }

            $expiresOn = Input::date($row, 'expires_on', required: false);

            if ($expiresOn !== null && BatchPicker::hasExpired($expiresOn, $this->work->today())) {
                throw Input::refuse('expires_on', sprintf(
                    '%s expired on %s. Do not book expired stock in.',
                    (string) $item['medicine_name'], $expiresOn,
                ));
            }

            $deliveries[] = [
                'item'      => $item,
                'quantity'  => $quantity,
                'batch_no'  => Input::optionalString($row, 'batch_no', 64),
                'expires_on' => $expiresOn,
                'unit_cost' => Input::money($row, 'unit_cost', required: false) ?? (int) $item['unit_cost'],
            ];
        }

        $this->work->write($context, 'Booking a delivery in', function (WriteStamp $stamp) use (
            $context, $purchaseOrderId, $order, $deliveries, $locationId, $items
        ): void {
            foreach ($deliveries as $delivery) {
                $item    = $delivery['item'];
                $batchId = Uuid::v4()->value;

                $this->procurement->insertBatch([
                    'id'                => $batchId,
                    'medicine_id'       => (string) $item['medicine_id'],
                    'batch_no'          => $delivery['batch_no'],
                    'expires_on'        => $delivery['expires_on'],
                    'location_id'       => $locationId === null ? null : (string) $locationId,
                    'purchase_order_id' => $purchaseOrderId,
                    'vendor_id'         => (string) $order['vendor_id'],
                    'received_quantity' => $delivery['quantity'],
                    'unit_cost'         => $delivery['unit_cost'],
                    'received_at'       => $stamp->at,
                    'received_by'       => $context->userId === '' ? null : $context->userId,
                    'is_quarantined'    => 0,
                    'quarantine_reason' => null,
                ], $stamp);

                // The ONE ledger (6.2), now carrying where and which batch.
                $this->stock->insert([
                    'id'            => Uuid::v4()->value,
                    'medicine_id'   => (string) $item['medicine_id'],
                    'movement_type' => StockMovementType::Receive->value,
                    'quantity'      => $delivery['quantity'],
                    'unit_cost'     => $delivery['unit_cost'],
                    'supplier'      => (string) ($order['vendor_name'] ?? ''),
                    'reason'        => 'PO ' . (string) $order['po_no'],
                    'ref_id'        => $purchaseOrderId,
                    'ref_type'      => 'purchase_order',
                    'moved_at'      => $stamp->at,
                    'moved_by'      => $context->userId,
                    'location_id'   => $locationId === null ? null : (string) $locationId,
                    'batch_id'      => $batchId,
                ], $stamp);

                $this->procurement->updatePurchaseOrderItem((string) $item['id'], [
                    'received_quantity' => (int) $item['received_quantity'] + $delivery['quantity'],
                    'unit_cost'         => $delivery['unit_cost'],
                ], $stamp);

                // FR-7.1: the catalogue's buy price follows the delivery, so
                // the margin report uses what was most recently paid.
                if ($delivery['unit_cost'] > 0) {
                    $this->catalog->update(CatalogKind::Medicine, (string) $item['medicine_id'],
                        ['buy_price' => $delivery['unit_cost']], $stamp);
                }

                $items[(string) $item['id']]['received_quantity'] =
                    (int) $item['received_quantity'] + $delivery['quantity'];
            }

            // Fully delivered only when every line is.
            $outstanding = false;

            foreach ($items as $item) {
                if ((int) $item['received_quantity'] < (int) $item['quantity']) {
                    $outstanding = true;
                    break;
                }
            }

            $this->procurement->updatePurchaseOrder($purchaseOrderId, [
                'status' => $outstanding
                    ? PurchaseOrderStatus::PartReceived->value
                    : PurchaseOrderStatus::Received->value,
            ], $stamp);
        });

        $this->log($context, 'purchase_order.received', 'purchase_order', $purchaseOrderId, [
            'lines' => \count($deliveries),
        ]);

        return $this->showPurchaseOrder($context, $purchaseOrderId);
    }

    public function cancelPurchaseOrder(HospitalContext $context, string $purchaseOrderId, array $input): array
    {
        $context->assertCan('procurement', AccessLevel::All);

        $order = $this->requirePurchaseOrder($context, $purchaseOrderId);

        if (!PurchaseOrderStatus::parse((string) $order['status'])->isCancellable()) {
            throw Input::refuse('order', 'That order is already closed.');
        }

        $reason = Input::reason($input);

        $this->work->write($context, 'Cancelling a purchase order', function (WriteStamp $stamp) use (
            $purchaseOrderId, $reason
        ): void {
            $this->procurement->updatePurchaseOrder($purchaseOrderId, [
                'status'        => PurchaseOrderStatus::Cancelled->value,
                'cancelled_at'  => $stamp->at,
                'cancel_reason' => $reason,
            ], $stamp);
        });

        $this->log($context, 'purchase_order.cancelled', 'purchase_order', $purchaseOrderId, ['reason' => $reason]);

        return $this->showPurchaseOrder($context, $purchaseOrderId);
    }

    // ── Batches ──────────────────────────────────────────────────────────────

    public function batchesOf(HospitalContext $context, string $medicineId, array $filters): array
    {
        $context->assertCan('procurement', AccessLevel::View);

        $today   = $this->work->today();
        $batches = $this->procurement->batchesOf(
            $medicineId,
            $context->branchFilterFor('procurement'),
            Input::optionalUuid($filters, 'location_id'),
        );

        return array_map(static fn(array $batch): array => $batch + [
            'daysToExpiry' => BatchPicker::daysUntilExpiry($batch['expires_on'] ?? null, $today),
            'hasExpired'   => BatchPicker::hasExpired($batch['expires_on'] ?? null, $today),
        ], $batches);
    }

    public function expiring(HospitalContext $context, array $filters): array
    {
        $context->assertCan('procurement', AccessLevel::View);

        $days   = Input::int($filters, 'within_days', min: 0, max: 3650, required: false) ?? 90;
        $paging = Input::paging($filters, default: 100);
        $today  = $this->work->today();

        $batches = $this->procurement->expiringBatches(
            $context->branchFilterFor('procurement'),
            $this->work->now()->modify('+' . $days . ' days')->format('Y-m-d'),
            $paging['perPage'],
            $paging['offset'],
        );

        return array_map(static fn(array $batch): array => $batch + [
            'daysToExpiry' => BatchPicker::daysUntilExpiry($batch['expires_on'] ?? null, $today),
            'hasExpired'   => BatchPicker::hasExpired($batch['expires_on'] ?? null, $today),
            'valueAtCost'  => max(0, (int) $batch['on_hand']) * (int) $batch['unit_cost'],
        ], $batches);
    }

    public function quarantineBatch(HospitalContext $context, string $batchId, array $input): array
    {
        $context->assertCan('procurement', AccessLevel::All);

        $branch = $context->branchFilterFor('procurement');
        $batch  = $this->procurement->batch($batchId, $branch);

        if ($batch === null) {
            throw Input::refuse('batch_id', 'That batch was not found.');
        }

        $quarantined = Input::bool($input, 'quarantined', true);
        $reason      = Input::reason($input);

        $this->work->write($context, 'Quarantining a batch', function (WriteStamp $stamp) use (
            $batchId, $quarantined, $reason
        ): void {
            $this->procurement->updateBatch($batchId, [
                'is_quarantined'    => $quarantined ? 1 : 0,
                'quarantine_reason' => $reason,
            ], $stamp);
        });

        $this->log($context, $quarantined ? 'batch.quarantined' : 'batch.released', 'batch', $batchId, [
            'reason' => $reason,
        ]);

        return $this->procurement->batch($batchId, $branch) ?? [];
    }

    // ── Transfers ────────────────────────────────────────────────────────────

    public function transfers(HospitalContext $context, array $filters): array
    {
        $context->assertCan('procurement', AccessLevel::View);

        $paging = Input::paging($filters);
        $page   = $this->procurement->transfers($context->branchFilterFor('procurement'), [
            'status'             => Input::optionalString($filters, 'status', 16),
            'from_location_id'   => Input::optionalUuid($filters, 'from_location_id'),
            'to_location_id'     => Input::optionalUuid($filters, 'to_location_id'),
            'discrepancies_only' => Input::bool($filters, 'discrepancies_only'),
        ], $paging['perPage'], $paging['offset']);

        return ['data' => $page['data'], 'page' => $paging['page'],
                'perPage' => $paging['perPage'], 'total' => $page['total']];
    }

    public function showTransfer(HospitalContext $context, string $transferId): array
    {
        $context->assertCan('procurement', AccessLevel::View);

        return [
            'transfer' => $this->requireTransfer($context, $transferId),
            'items'    => $this->procurement->transferItems($transferId),
        ];
    }

    public function requestTransfer(HospitalContext $context, array $input): array
    {
        $context->assertCan('procurement', AccessLevel::Create);

        $from = Input::uuid($input, 'from_location_id');
        $to   = Input::uuid($input, 'to_location_id');

        if ($from === $to) {
            throw Input::refuse('to_location_id', 'A transfer has to go somewhere else.');
        }

        $this->requireLocation($context, $from);
        $this->requireLocation($context, $to);

        $lines = $this->orderLines($context, Input::rows($input, 'items', min: 1, max: 200));
        $id    = Uuid::v4()->value;

        $this->work->write($context, 'Requesting a transfer', function (WriteStamp $stamp) use (
            $context, $id, $from, $to, $lines, $input
        ): void {
            $this->procurement->insertTransfer([
                'id'               => $id,
                'transfer_no'      => $this->sequences->nextNumber(
                    (string) $context->branchId, $context->branchCode, 'stock_transfer', $stamp->at,
                ),
                'from_location_id' => $from,
                'to_location_id'   => $to,
                'status'           => TransferStatus::Ordered->value,
                'requested_by'     => $context->userId === '' ? null : $context->userId,
                'requested_at'     => $stamp->at,
                'approved_by'      => null,
                'approved_at'      => null,
                'dispatched_by'    => null,
                'dispatched_at'    => null,
                'acknowledged_by'  => null,
                'acknowledged_at'  => null,
                'cancelled_at'     => null,
                'cancel_reason'    => null,
                'has_discrepancy'  => 0,
                'notes'            => Input::optionalString($input, 'notes', 2000),
            ], $stamp);

            foreach ($lines as $line) {
                $this->procurement->insertTransferItem([
                    'id'                 => Uuid::v4()->value,
                    'stock_transfer_id'  => $id,
                    'medicine_id'        => $line['medicine_id'],
                    'medicine_name'      => $line['medicine_name'],
                    'batch_id'           => null,
                    'requested_quantity' => $line['quantity'],
                    'issued_quantity'    => 0,
                    'received_quantity'  => 0,
                    'notes'              => $line['notes'],
                ], $stamp);
            }
        });

        $this->log($context, 'transfer.requested', 'transfer', $id, ['lines' => \count($lines)]);

        return $this->showTransfer($context, $id);
    }

    public function approveTransfer(HospitalContext $context, string $transferId, array $input): array
    {
        $context->assertCan('procurement', AccessLevel::All);

        $transfer = $this->requireTransfer($context, $transferId);

        if (TransferStatus::parse((string) $transfer['status']) !== TransferStatus::Ordered) {
            throw Input::refuse('transfer', 'That transfer is not waiting for approval.');
        }

        $this->work->write($context, 'Approving a transfer', function (WriteStamp $stamp) use (
            $context, $transferId
        ): void {
            $this->procurement->updateTransfer($transferId, [
                'status'      => TransferStatus::Approved->value,
                'approved_by' => $context->userId === '' ? null : $context->userId,
                'approved_at' => $stamp->at,
            ], $stamp);
        });

        $this->log($context, 'transfer.approved', 'transfer', $transferId, []);

        return $this->showTransfer($context, $transferId);
    }

    public function dispatchTransfer(HospitalContext $context, string $transferId, array $input): array
    {
        $context->assertCan('procurement', AccessLevel::Create);

        $branch   = $context->branchFilterFor('procurement');
        $transfer = $this->requireTransfer($context, $transferId);

        if (TransferStatus::parse((string) $transfer['status']) !== TransferStatus::Approved) {
            throw Input::refuse('transfer', 'A transfer has to be approved before it is sent.');
        }

        $items   = array_column($this->procurement->transferItems($transferId), null, 'id');
        $issues  = [];

        foreach (Input::rows($input, 'items', min: 1, max: 200) as $row) {
            $itemId = Input::uuid($row, 'item_id');
            $item   = $items[$itemId] ?? null;

            if ($item === null) {
                throw Input::refuse('item_id', 'That line is not on this transfer.');
            }

            $quantity = (int) Input::int($row, 'issued_quantity', min: 0, max: 10_000_000);

            if ($quantity === 0) {
                continue;
            }

            // The sending store must actually have it. Checked per STORE, not
            // hospital-wide: the main store having stock is no use when the
            // boxes are supposed to leave the dispensary.
            $onHand = $this->procurement->onHandAt((string) $item['medicine_id'],
                (string) $transfer['from_location_id'], $branch);

            if ($quantity > $onHand) {
                throw new \DomainException(sprintf(
                    '%s has only %d in %s, and %d was to be sent.',
                    (string) $item['medicine_name'], $onHand,
                    (string) $transfer['from_location_name'], $quantity,
                ));
            }

            $issues[] = ['item' => $item, 'quantity' => $quantity];
        }

        if ($issues === []) {
            throw Input::refuse('items', 'Nothing was sent.');
        }

        $this->work->write($context, 'Sending a transfer', function (WriteStamp $stamp) use (
            $context, $transferId, $transfer, $issues
        ): void {
            foreach ($issues as $issue) {
                $item = $issue['item'];

                // THE OUTBOUND LEG: a NEGATIVE adjust at the sending store.
                // See the class note — this is the only shape that is right
                // per store and hospital-wide at the same time.
                $this->stock->insert([
                    'id'            => Uuid::v4()->value,
                    'medicine_id'   => (string) $item['medicine_id'],
                    'movement_type' => StockMovementType::Adjust->value,
                    'quantity'      => -$issue['quantity'],
                    'unit_cost'     => 0,
                    'supplier'      => null,
                    'reason'        => 'Transfer ' . (string) $transfer['transfer_no']
                        . ' to ' . (string) $transfer['to_location_name'],
                    'ref_id'        => $transferId,
                    'ref_type'      => 'stock_transfer_out',
                    'moved_at'      => $stamp->at,
                    'moved_by'      => $context->userId,
                    'location_id'   => (string) $transfer['from_location_id'],
                    'batch_id'      => null,
                ], $stamp);

                $this->procurement->updateTransferItem((string) $item['id'], [
                    'issued_quantity' => $issue['quantity'],
                ], $stamp);
            }

            $this->procurement->updateTransfer($transferId, [
                'status'        => TransferStatus::Dispatched->value,
                'dispatched_by' => $context->userId === '' ? null : $context->userId,
                'dispatched_at' => $stamp->at,
            ], $stamp);
        });

        $this->log($context, 'transfer.dispatched', 'transfer', $transferId, ['lines' => \count($issues)]);

        return $this->showTransfer($context, $transferId);
    }

    public function acknowledgeTransfer(HospitalContext $context, string $transferId, array $input): array
    {
        $context->assertCan('procurement', AccessLevel::Create);

        $transfer = $this->requireTransfer($context, $transferId);

        if (TransferStatus::parse((string) $transfer['status']) !== TransferStatus::Dispatched) {
            throw Input::refuse('transfer', 'That transfer has not been sent yet.');
        }

        $items     = array_column($this->procurement->transferItems($transferId), null, 'id');
        $receipts  = [];
        $shortfall = false;

        foreach (Input::rows($input, 'items', min: 1, max: 200) as $row) {
            $itemId = Input::uuid($row, 'item_id');
            $item   = $items[$itemId] ?? null;

            if ($item === null) {
                throw Input::refuse('item_id', 'That line is not on this transfer.');
            }

            $quantity = (int) Input::int($row, 'received_quantity', min: 0, max: 10_000_000);
            $issued   = (int) $item['issued_quantity'];

            if ($quantity > $issued) {
                throw Input::refuse('received_quantity', sprintf(
                    '%s: %d was sent and %d cannot arrive.',
                    (string) $item['medicine_name'], $issued, $quantity,
                ));
            }

            if ($quantity !== $issued) {
                $shortfall = true;
            }

            $receipts[] = ['item' => $item, 'quantity' => $quantity];
        }

        // Any line the ward did not report on at all is a line that did not
        // arrive. Silence is not agreement.
        foreach ($items as $item) {
            $reported = false;

            foreach ($receipts as $receipt) {
                if ((string) $receipt['item']['id'] === (string) $item['id']) {
                    $reported = true;
                    break;
                }
            }

            if (!$reported && (int) $item['issued_quantity'] > 0) {
                $shortfall  = true;
                $receipts[] = ['item' => $item, 'quantity' => 0];
            }
        }

        $this->work->write($context, 'Receiving a transfer', function (WriteStamp $stamp) use (
            $context, $transferId, $transfer, $receipts, $shortfall
        ): void {
            foreach ($receipts as $receipt) {
                $item = $receipt['item'];

                if ($receipt['quantity'] > 0) {
                    // THE INBOUND LEG.
                    $this->stock->insert([
                        'id'            => Uuid::v4()->value,
                        'medicine_id'   => (string) $item['medicine_id'],
                        'movement_type' => StockMovementType::Adjust->value,
                        'quantity'      => $receipt['quantity'],
                        'unit_cost'     => 0,
                        'supplier'      => null,
                        'reason'        => 'Transfer ' . (string) $transfer['transfer_no']
                            . ' from ' . (string) $transfer['from_location_name'],
                        'ref_id'        => $transferId,
                        'ref_type'      => 'stock_transfer_in',
                        'moved_at'      => $stamp->at,
                        'moved_by'      => $context->userId,
                        'location_id'   => (string) $transfer['to_location_id'],
                        'batch_id'      => null,
                    ], $stamp);
                }

                $this->procurement->updateTransferItem((string) $item['id'], [
                    'received_quantity' => $receipt['quantity'],
                ], $stamp);
            }

            $this->procurement->updateTransfer($transferId, [
                'status'          => TransferStatus::Acknowledged->value,
                'acknowledged_by' => $context->userId === '' ? null : $context->userId,
                'acknowledged_at' => $stamp->at,
                // THE WHOLE REASON FOR FOUR STEPS. The two boxes nobody can
                // account for are a flag on a record, not a quiet shortage the
                // ward discovers at its next count.
                'has_discrepancy' => $shortfall ? 1 : 0,
            ], $stamp);
        });

        $this->log($context, 'transfer.acknowledged', 'transfer', $transferId, [
            'discrepancy' => $shortfall,
        ]);

        return $this->showTransfer($context, $transferId);
    }

    public function cancelTransfer(HospitalContext $context, string $transferId, array $input): array
    {
        $context->assertCan('procurement', AccessLevel::All);

        $transfer = $this->requireTransfer($context, $transferId);

        if (!TransferStatus::parse((string) $transfer['status'])->isCancellable()) {
            throw Input::refuse('transfer', 'The stock has already left. Send it back as a new transfer.');
        }

        $reason = Input::reason($input);

        $this->work->write($context, 'Cancelling a transfer', function (WriteStamp $stamp) use ($transferId, $reason): void {
            $this->procurement->updateTransfer($transferId, [
                'status'        => TransferStatus::Cancelled->value,
                'cancelled_at'  => $stamp->at,
                'cancel_reason' => $reason,
            ], $stamp);
        });

        $this->log($context, 'transfer.cancelled', 'transfer', $transferId, ['reason' => $reason]);

        return $this->showTransfer($context, $transferId);
    }

    // ── Stock takes ──────────────────────────────────────────────────────────

    public function stockCounts(HospitalContext $context, array $filters): array
    {
        $context->assertCan('procurement', AccessLevel::View);

        $paging = Input::paging($filters);
        $page   = $this->procurement->counts($context->branchFilterFor('procurement'), [
            'status'      => Input::optionalString($filters, 'status', 16),
            'location_id' => Input::optionalUuid($filters, 'location_id'),
        ], $paging['perPage'], $paging['offset']);

        return ['data' => $page['data'], 'page' => $paging['page'],
                'perPage' => $paging['perPage'], 'total' => $page['total']];
    }

    public function showStockCount(HospitalContext $context, string $countId): array
    {
        $context->assertCan('procurement', AccessLevel::View);

        $count = $this->requireCount($context, $countId);
        $lines = $this->procurement->countItems($countId);

        return [
            'count'   => $count,
            'items'   => array_map(static fn(array $line): array => $line + [
                'needsReview' => CountVariance::needsReview($line),
            ], $lines),
            'summary' => CountVariance::summarise($lines),
        ];
    }

    public function startStockCount(HospitalContext $context, array $input): array
    {
        $context->assertCan('procurement', AccessLevel::Create);

        $branch     = $context->branchFilterFor('procurement');
        $locationId = Input::optionalUuid($input, 'location_id');

        if ($locationId !== null) {
            $this->requireLocation($context, $locationId);
        }

        $sheet = $this->procurement->countSheet($branch, $locationId);

        if ($sheet === []) {
            throw Input::refuse('location_id', 'There is nothing to count.');
        }

        $id = Uuid::v4()->value;

        $this->work->write($context, 'Starting a stock take', function (WriteStamp $stamp) use (
            $context, $id, $locationId, $sheet, $input
        ): void {
            $this->procurement->insertCount([
                'id'                => $id,
                'count_no'          => $this->sequences->nextNumber(
                    (string) $context->branchId, $context->branchCode, 'stock_count', $stamp->at,
                ),
                'location_id'       => $locationId,
                'status'            => 'open',
                'started_at'        => $stamp->at,
                'started_by'        => $context->userId === '' ? null : $context->userId,
                'counted_at'        => null,
                'approved_at'       => null,
                'approved_by'       => null,
                'line_count'        => \count($sheet),
                'variance_quantity' => 0,
                'variance_value'    => 0,
                'notes'             => Input::optionalString($input, 'notes', 2000),
            ], $stamp);

            foreach ($sheet as $line) {
                $this->procurement->insertCountItem([
                    'id'               => Uuid::v4()->value,
                    'stock_count_id'   => $id,
                    'medicine_id'      => $line['medicine_id'],
                    'medicine_name'    => $line['medicine_name'],
                    // FROZEN. Recomputing the variance later against today's
                    // figure would change it every time somebody made a sale,
                    // and the count would never reconcile to anything.
                    'system_quantity'  => $line['system_quantity'],
                    'counted_quantity' => 0,
                    'variance'         => 0,
                    'unit_cost'        => $line['unit_cost'],
                    'reason'           => null,
                    'counted_by'       => null,
                    'counted_at'       => null,
                ], $stamp);
            }
        });

        $this->log($context, 'stock_count.started', 'stock_count', $id, ['lines' => \count($sheet)]);

        return $this->showStockCount($context, $id);
    }

    public function recordCount(HospitalContext $context, string $countId, array $input): array
    {
        $context->assertCan('procurement', AccessLevel::Create);

        $count = $this->requireCount($context, $countId);

        if ((string) $count['status'] !== 'open') {
            throw Input::refuse('count', 'That stock take is closed.');
        }

        $lines    = array_column($this->procurement->countItems($countId), null, 'id');
        $recorded = [];

        foreach (Input::rows($input, 'items', min: 1, max: 1000) as $row) {
            $itemId = Input::uuid($row, 'item_id');
            $line   = $lines[$itemId] ?? null;

            if ($line === null) {
                throw Input::refuse('item_id', 'That line is not on this stock take.');
            }

            $counted  = (int) Input::int($row, 'counted_quantity', min: 0, max: 10_000_000);
            $variance = $counted - (int) $line['system_quantity'];

            // A discrepancy worth reviewing must say WHY before it is posted,
            // because the adjustment it becomes is irreversible stock movement.
            if ($variance !== 0
                && CountVariance::needsReview($line + ['counted_quantity' => $counted])
                && trim((string) ($row['reason'] ?? '')) === '') {
                throw Input::refuse('reason', sprintf(
                    '%s is out by %d. Say why before this is posted.',
                    (string) $line['medicine_name'], $variance,
                ));
            }

            $recorded[] = [
                'line'     => $line,
                'counted'  => $counted,
                'variance' => $variance,
                'reason'   => Input::optionalString($row, 'reason', 255),
            ];
        }

        $this->work->write($context, 'Recording a count', function (WriteStamp $stamp) use (
            $context, $countId, $recorded
        ): void {
            foreach ($recorded as $entry) {
                $this->procurement->updateCountItem((string) $entry['line']['id'], [
                    'counted_quantity' => $entry['counted'],
                    'variance'         => $entry['variance'],
                    'reason'           => $entry['reason'],
                    'counted_by'       => $context->userId === '' ? null : $context->userId,
                    'counted_at'       => $stamp->at,
                ], $stamp);
            }

            $summary = CountVariance::summarise(array_map(
                static fn(array $e): array => [
                    'system_quantity'  => (int) $e['line']['system_quantity'],
                    'counted_quantity' => $e['counted'],
                    'unit_cost'        => (int) $e['line']['unit_cost'],
                ],
                $recorded,
            ));

            $this->procurement->updateCount($countId, [
                'status'            => 'counted',
                'counted_at'        => $stamp->at,
                'variance_quantity' => $summary['variance'],
                'variance_value'    => $summary['value'],
            ], $stamp);
        });

        $this->log($context, 'stock_count.recorded', 'stock_count', $countId, ['lines' => \count($recorded)]);

        return $this->showStockCount($context, $countId);
    }

    public function approveStockCount(HospitalContext $context, string $countId, array $input): array
    {
        // ALL: approving a count posts stock adjustments, which is FR-7.5
        // territory — the destructive end of the stock ledger.
        $context->assertCan('procurement', AccessLevel::All);

        $count = $this->requireCount($context, $countId);

        if ((string) $count['status'] !== 'counted') {
            throw Input::refuse('count', 'A stock take has to be counted before it is approved.');
        }

        $lines   = $this->procurement->countItems($countId);
        $posting = array_values(array_filter($lines, static fn(array $l): bool => (int) $l['variance'] !== 0));

        $this->work->write($context, 'Approving a stock take', function (WriteStamp $stamp) use (
            $context, $countId, $count, $posting, $input
        ): void {
            foreach ($posting as $line) {
                $this->stock->insert([
                    'id'            => Uuid::v4()->value,
                    'medicine_id'   => (string) $line['medicine_id'],
                    'movement_type' => StockMovementType::Adjust->value,
                    'quantity'      => (int) $line['variance'],
                    'unit_cost'     => (int) $line['unit_cost'],
                    'supplier'      => null,
                    'reason'        => 'Stock take ' . (string) $count['count_no']
                        . ((string) ($line['reason'] ?? '') === '' ? '' : ': ' . (string) $line['reason']),
                    'ref_id'        => $countId,
                    'ref_type'      => 'stock_count',
                    'moved_at'      => $stamp->at,
                    'moved_by'      => $context->userId,
                    'location_id'   => $count['location_id'] === null ? null : (string) $count['location_id'],
                    'batch_id'      => null,
                ], $stamp);
            }

            $this->procurement->updateCount($countId, [
                'status'      => 'approved',
                'approved_at' => $stamp->at,
                'approved_by' => $context->userId === '' ? null : $context->userId,
                'notes'       => Input::optionalString($input, 'notes', 2000) ?? $count['notes'],
            ], $stamp);
        });

        $this->log($context, 'stock_count.approved', 'stock_count', $countId, [
            'adjustments' => \count($posting),
            'variance'    => (int) $count['variance_quantity'],
        ]);

        return $this->showStockCount($context, $countId);
    }

    // ── Internals ────────────────────────────────────────────────────────────

    /**
     * Validate a set of {medicine_id, quantity} rows against the catalogue.
     *
     * @param  list<array<string, mixed>> $rows
     * @return list<array{medicine_id: string, medicine_name: string, quantity: int, unit_cost: int, notes: ?string}>
     */
    private function orderLines(HospitalContext $context, array $rows): array
    {
        $branch = $context->branchFilterFor('procurement');
        $ids    = array_map(static fn(array $r): string => Input::uuid($r, 'medicine_id'), $rows);
        $known  = $this->catalog->findMany(CatalogKind::Medicine, $ids, $branch);

        $lines = [];

        foreach ($rows as $row) {
            $medicineId = Input::uuid($row, 'medicine_id');
            $medicine   = $known[$medicineId] ?? null;

            if ($medicine === null) {
                throw Input::refuse('medicine_id', 'That medicine is not in the catalogue.');
            }

            $lines[] = [
                'medicine_id'   => $medicineId,
                'medicine_name' => (string) $medicine['name'],
                'quantity'      => (int) Input::int($row, 'quantity', min: 1, max: 10_000_000),
                'unit_cost'     => Input::money($row, 'unit_cost', required: false) ?? (int) $medicine['buy_price'],
                'notes'         => Input::optionalString($row, 'notes', 255),
            ];
        }

        return $lines;
    }

    /** @return array<string, mixed> */
    private function requireVendor(HospitalContext $context, string $vendorId): array
    {
        $vendor = $this->procurement->vendor($vendorId, $context->branchFilterFor('procurement'));

        if ($vendor === null) {
            throw Input::refuse('vendor_id', 'That vendor was not found.');
        }

        return $vendor;
    }

    /** @return array<string, mixed> */
    private function requireLocation(HospitalContext $context, string $locationId): array
    {
        $location = $this->procurement->location($locationId, $context->branchFilterFor('procurement'));

        if ($location === null) {
            throw Input::refuse('location_id', 'That store was not found.');
        }

        return $location;
    }

    /** @return array<string, mixed> */
    private function requirePurchaseOrder(HospitalContext $context, string $purchaseOrderId): array
    {
        $order = $this->procurement->purchaseOrder($purchaseOrderId, $context->branchFilterFor('procurement'));

        if ($order === null) {
            throw Input::refuse('purchase_order_id', 'That purchase order was not found.');
        }

        return $order;
    }

    /** @return array<string, mixed> */
    private function requireTransfer(HospitalContext $context, string $transferId): array
    {
        $transfer = $this->procurement->transfer($transferId, $context->branchFilterFor('procurement'));

        if ($transfer === null) {
            throw Input::refuse('transfer_id', 'That transfer was not found.');
        }

        return $transfer;
    }

    /** @return array<string, mixed> */
    private function requireCount(HospitalContext $context, string $countId): array
    {
        $count = $this->procurement->count($countId, $context->branchFilterFor('procurement'));

        if ($count === null) {
            throw Input::refuse('count_id', 'That stock take was not found.');
        }

        return $count;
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
