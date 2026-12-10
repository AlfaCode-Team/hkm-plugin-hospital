<?php

declare(strict_types=1);

namespace Plugins\Hospital\API\Contracts;

use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Application\Context\WriteStamp;

/**
 * SRS 5.7 — medicine stock.
 *
 * On-hand is always a SUM over `hms_stock_movements` (6.2: "Do not store a
 * separately editable quantity"), so there is no `setQuantity` here and never
 * will be. Stock changes by recording what happened to it.
 */
interface StockServiceContract
{
    /**
     * FR-7.3 and the 8.2 stock status report: quantity on hand, quantity sold
     * in the period, and stock value, per medicine.
     *
     * @param  array<string, mixed> $filters  from, to, low_only
     * @return list<array<string, mixed>>
     */
    public function report(HospitalContext $context, array $filters): array;

    /** FR-7.4: medicines at or below their reorder level. */
    public function lowStock(HospitalContext $context): array;

    /** FR-7.1: record opening stock or a delivery. */
    public function receive(HospitalContext $context, array $input): array;

    /**
     * FR-7.5: "manual stock adjustment (damage, loss, correction) with a
     * mandatory reason, logged to the audit trail."
     *
     * @param array<string, mixed> $input  medicine_id, quantity (signed), reason
     */
    public function adjust(HospitalContext $context, array $input): array;

    /**
     * Take stock off the shelf for a sale or a dispensing, inside the caller's
     * transaction.
     *
     * FR-7.6's block lives here: a line that exceeds what is on hand is refused
     * unless an administrator has allowed negative stock in settings.
     *
     * @param  list<array{medicine_id: string, quantity: int, unit_cost?: int}> $lines
     * @param  string $refType  bill | prescription
     */
    public function take(HospitalContext $context, WriteStamp $stamp, array $lines, string $refId, string $refType): void;

    /** FR-8.5: a voided sale puts the stock back. */
    public function restore(HospitalContext $context, WriteStamp $stamp, array $lines, string $refId, string $refType, string $reason): void;

    /**
     * @param  array<string, mixed> $filters  page, per_page
     * @return array{data: list<array<string, mixed>>, onHand: int}
     */
    public function movements(HospitalContext $context, string $medicineId, array $filters): array;
}
