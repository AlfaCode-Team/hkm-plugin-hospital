<?php

declare(strict_types=1);

namespace Plugins\Hospital\API\Contracts;

use Plugins\Hospital\Application\Context\HospitalContext;

/**
 * Where the stock comes from and where it is kept.
 *
 * FR-7.7 deferred expiry, batches and purchase orders. This is them, plus the
 * two things that turn out to be inseparable from them: more than one store,
 * and a stock take that posts its own adjustments.
 */
interface ProcurementServiceContract
{
    // ── Vendors ──────────────────────────────────────────────────────────────

    /** @return array{data: list<array<string, mixed>>, page: int, perPage: int, total: int} */
    public function vendors(HospitalContext $context, array $filters): array;

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function createVendor(HospitalContext $context, array $input): array;

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function updateVendor(HospitalContext $context, string $vendorId, array $input): array;

    // ── Stores ───────────────────────────────────────────────────────────────

    /** @return list<array<string, mixed>> */
    public function locations(HospitalContext $context, array $filters): array;

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function createLocation(HospitalContext $context, array $input): array;

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function updateLocation(HospitalContext $context, string $locationId, array $input): array;

    // ── Purchase orders ──────────────────────────────────────────────────────

    /** @return array{data: list<array<string, mixed>>, page: int, perPage: int, total: int} */
    public function purchaseOrders(HospitalContext $context, array $filters): array;

    /** @return array<string, mixed> the order and its lines */
    public function showPurchaseOrder(HospitalContext $context, string $purchaseOrderId): array;

    /** @param array<string, mixed> $input  vendor_id, items[] @return array<string, mixed> */
    public function createPurchaseOrder(HospitalContext $context, array $input): array;

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function updatePurchaseOrder(HospitalContext $context, string $purchaseOrderId, array $input): array;

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function submitPurchaseOrder(HospitalContext $context, string $purchaseOrderId, array $input): array;

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function approvePurchaseOrder(HospitalContext $context, string $purchaseOrderId, array $input): array;

    /**
     * Book a delivery in: creates the batch, moves the stock, and advances the
     * order to part-delivered or delivered.
     *
     * @param  array<string, mixed> $input  items[]{item_id, quantity, batch_no, expires_on, unit_cost}
     * @return array<string, mixed>
     */
    public function receiveDelivery(HospitalContext $context, string $purchaseOrderId, array $input): array;

    /** @param array<string, mixed> $input  reason @return array<string, mixed> */
    public function cancelPurchaseOrder(HospitalContext $context, string $purchaseOrderId, array $input): array;

    // ── Batches ──────────────────────────────────────────────────────────────

    /** @return list<array<string, mixed>> every batch of one medicine, with what is left */
    public function batchesOf(HospitalContext $context, string $medicineId, array $filters): array;

    /** @return list<array<string, mixed>> what is expiring, or has */
    public function expiring(HospitalContext $context, array $filters): array;

    /**
     * Pull a batch from sale, or put it back. Quarantined stock still exists —
     * it is on the shelf and in the valuation.
     *
     * @param  array<string, mixed> $input  quarantined, reason
     * @return array<string, mixed>
     */
    public function quarantineBatch(HospitalContext $context, string $batchId, array $input): array;

    // ── Transfers ────────────────────────────────────────────────────────────

    /** @return array{data: list<array<string, mixed>>, page: int, perPage: int, total: int} */
    public function transfers(HospitalContext $context, array $filters): array;

    /** @return array<string, mixed> */
    public function showTransfer(HospitalContext $context, string $transferId): array;

    /** @param array<string, mixed> $input  from_location_id, to_location_id, items[] @return array<string, mixed> */
    public function requestTransfer(HospitalContext $context, array $input): array;

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function approveTransfer(HospitalContext $context, string $transferId, array $input): array;

    /**
     * Send it. Stock leaves the sending store here, and nowhere else.
     *
     * @param  array<string, mixed> $input  items[]{item_id, issued_quantity}
     * @return array<string, mixed>
     */
    public function dispatchTransfer(HospitalContext $context, string $transferId, array $input): array;

    /**
     * Receive it. What arrived is recorded as what arrived, and any gap
     * against what was sent is flagged rather than absorbed.
     *
     * @param  array<string, mixed> $input  items[]{item_id, received_quantity}
     * @return array<string, mixed>
     */
    public function acknowledgeTransfer(HospitalContext $context, string $transferId, array $input): array;

    /** @param array<string, mixed> $input  reason @return array<string, mixed> */
    public function cancelTransfer(HospitalContext $context, string $transferId, array $input): array;

    // ── Stock takes ──────────────────────────────────────────────────────────

    /** @return array{data: list<array<string, mixed>>, page: int, perPage: int, total: int} */
    public function stockCounts(HospitalContext $context, array $filters): array;

    /** @return array<string, mixed> the count, its lines and the variance summary */
    public function showStockCount(HospitalContext $context, string $countId): array;

    /**
     * Freeze a worksheet: every active medicine with what the system believes
     * it holds, AT THIS MOMENT.
     *
     * @param  array<string, mixed> $input  location_id
     * @return array<string, mixed>
     */
    public function startStockCount(HospitalContext $context, array $input): array;

    /** @param array<string, mixed> $input  items[]{item_id, counted_quantity, reason} @return array<string, mixed> */
    public function recordCount(HospitalContext $context, string $countId, array $input): array;

    /**
     * Approve it, and post one stock adjustment per line that differs.
     *
     * @param  array<string, mixed> $input  notes
     * @return array<string, mixed>
     */
    public function approveStockCount(HospitalContext $context, string $countId, array $input): array;
}
