<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Domain;

use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Domain\Services\BatchPicker;
use Plugins\Hospital\Domain\Services\CountVariance;
use Plugins\Hospital\Domain\ValueObjects\PurchaseOrderStatus;
use Plugins\Hospital\Domain\ValueObjects\TransferStatus;

/** Picking from batches, and what a stock take found. */
final class ProcurementRulesTest extends TestCase
{
    private function batch(string $id, int $onHand, ?string $expires, bool $quarantined = false): array
    {
        return ['id' => $id, 'on_hand' => $onHand, 'expires_on' => $expires, 'is_quarantined' => $quarantined];
    }

    // ── First expiry, first out ──────────────────────────────────────────────

    public function test_the_soonest_to_expire_goes_first_even_if_it_arrived_last(): void
    {
        // THE WHOLE POINT. A supplier cleared short-dated stock last week.
        // FIFO would dispense the 2028 batch and throw the 2027 one away.
        $picked = BatchPicker::pick([
            $this->batch('old-long-life', 100, '2028-06-30'),
            $this->batch('new-short-life', 100, '2027-01-31'),
        ], 40, '2026-12-01');

        self::assertCount(1, $picked['picks']);
        self::assertSame('new-short-life', $picked['picks'][0]['batch_id']);
        self::assertSame(40, $picked['picks'][0]['quantity']);
        self::assertSame(0, $picked['short']);
    }

    public function test_a_pick_spills_onto_the_next_batch_when_one_is_not_enough(): void
    {
        $picked = BatchPicker::pick([
            $this->batch('a', 30, '2027-01-31'),
            $this->batch('b', 100, '2027-06-30'),
        ], 50, '2026-12-01');

        self::assertCount(2, $picked['picks']);
        self::assertSame(['a', 30], [$picked['picks'][0]['batch_id'], $picked['picks'][0]['quantity']]);
        self::assertSame(['b', 20], [$picked['picks'][1]['batch_id'], $picked['picks'][1]['quantity']]);
        self::assertSame(0, $picked['short']);
    }

    public function test_a_batch_with_no_expiry_is_used_last(): void
    {
        // It cannot be lost to a date, so nothing is gained by using it first.
        $picked = BatchPicker::pick([
            $this->batch('undated', 100, null),
            $this->batch('dated', 10, '2027-03-31'),
        ], 20, '2026-12-01');

        self::assertSame('dated', $picked['picks'][0]['batch_id']);
        self::assertSame('undated', $picked['picks'][1]['batch_id']);
    }

    public function test_expired_and_quarantined_batches_are_never_picked(): void
    {
        $picked = BatchPicker::pick([
            $this->batch('expired', 500, '2026-11-30'),
            $this->batch('recalled', 500, '2028-01-01', quarantined: true),
            $this->batch('good', 10, '2027-01-01'),
        ], 50, '2026-12-01');

        self::assertCount(1, $picked['picks']);
        self::assertSame('good', $picked['picks'][0]['batch_id']);
        self::assertSame(40, $picked['short'], 'the caller is told what could not be covered');
    }

    public function test_a_batch_is_good_through_its_expiry_date(): void
    {
        // "Expires 2026-12-31" means it may be dispensed all of the 31st. A
        // pharmacy told the stock is expired does not dispense it.
        self::assertFalse(BatchPicker::hasExpired('2026-12-31', '2026-12-31'));
        self::assertTrue(BatchPicker::hasExpired('2026-12-31', '2027-01-01'));
        self::assertFalse(BatchPicker::hasExpired(null, '2099-01-01'));
    }

    public function test_days_until_expiry_goes_negative_once_it_has_passed(): void
    {
        self::assertSame(30, BatchPicker::daysUntilExpiry('2026-12-31', '2026-12-01'));
        self::assertSame(0, BatchPicker::daysUntilExpiry('2026-12-01', '2026-12-01'));
        self::assertSame(-5, BatchPicker::daysUntilExpiry('2026-11-26', '2026-12-01'));
        self::assertNull(BatchPicker::daysUntilExpiry(null, '2026-12-01'));
    }

    public function test_the_expiry_report_catches_what_is_close_and_what_is_already_gone(): void
    {
        self::assertTrue(BatchPicker::isExpiringSoon($this->batch('a', 1, '2027-01-15'), '2026-12-01', 90));
        self::assertTrue(BatchPicker::isExpiringSoon($this->batch('b', 1, '2026-11-01'), '2026-12-01', 90));
        self::assertFalse(BatchPicker::isExpiringSoon($this->batch('c', 1, '2028-01-01'), '2026-12-01', 90));
        self::assertFalse(BatchPicker::isExpiringSoon($this->batch('d', 1, null), '2026-12-01', 90));
    }

    public function test_an_empty_batch_is_skipped_rather_than_picked_for_zero(): void
    {
        $picked = BatchPicker::pick([
            $this->batch('empty', 0, '2027-01-01'),
            $this->batch('full', 50, '2027-06-01'),
        ], 10, '2026-12-01');

        self::assertCount(1, $picked['picks']);
        self::assertSame('full', $picked['picks'][0]['batch_id']);
    }

    public function test_picking_nothing_picks_nothing(): void
    {
        $picked = BatchPicker::pick([$this->batch('a', 50, '2027-01-01')], 0, '2026-12-01');

        self::assertSame([], $picked['picks']);
        self::assertSame(0, $picked['short']);
    }

    // ── What the count found ─────────────────────────────────────────────────

    private function line(int $system, int $counted, int $cost = 1_000): array
    {
        return ['system_quantity' => $system, 'counted_quantity' => $counted, 'unit_cost' => $cost];
    }

    public function test_a_shortage_is_negative(): void
    {
        // The sign convention everybody reverses once. A report that shows
        // losses as gains is worse than no report.
        self::assertSame(-5, CountVariance::varianceOf($this->line(100, 95)));
        self::assertSame(3, CountVariance::varianceOf($this->line(100, 103)));
    }

    public function test_the_summary_keeps_losses_and_gains_apart(): void
    {
        $summary = CountVariance::summarise([
            $this->line(100, 90, 1_000),   // 10 short, 10,000 lost
            $this->line(50, 58, 2_000),    // 8 over
            $this->line(20, 20, 500),      // right
        ]);

        self::assertSame(3, $summary['lines']);
        self::assertSame(168, $summary['counted']);
        self::assertSame(-2, $summary['variance']);
        self::assertSame(10, $summary['shortage']);
        self::assertSame(8, $summary['surplus']);
        self::assertSame(6_000, $summary['value']);
        // A net value near zero can hide a large loss cancelled by a large
        // surplus, which is two mistakes rather than none.
        self::assertSame(10_000, $summary['lossValue']);
    }

    public function test_a_perfect_count_has_no_variance(): void
    {
        $summary = CountVariance::summarise([$this->line(100, 100), $this->line(5, 5)]);

        self::assertSame(0, $summary['variance']);
        self::assertSame(0, $summary['lossValue']);
    }

    public function test_an_expensive_discrepancy_is_flagged_however_small(): void
    {
        // One missing vial of a costly drug.
        self::assertTrue(CountVariance::needsReview($this->line(40, 39, 150_000)));
        self::assertFalse(CountVariance::needsReview($this->line(1000, 999, 100)));
    }

    public function test_a_large_proportion_is_flagged_however_cheap(): void
    {
        // Five missing boxes of gloves out of twenty.
        self::assertTrue(CountVariance::needsReview($this->line(20, 15, 500)));
        self::assertFalse(CountVariance::needsReview($this->line(2000, 1995, 500)));
    }

    public function test_stock_appearing_from_nowhere_is_always_worth_a_look(): void
    {
        // The system said zero and there are forty on the shelf: a delivery
        // was never booked in.
        self::assertTrue(CountVariance::needsReview($this->line(0, 40, 10)));
    }

    public function test_a_line_that_matched_needs_no_review(): void
    {
        self::assertFalse(CountVariance::needsReview($this->line(100, 100, 999_999)));
    }

    // ── The two state machines ───────────────────────────────────────────────

    public function test_stock_only_counts_as_moved_once_it_is_dispatched(): void
    {
        self::assertFalse(TransferStatus::Ordered->stockHasMoved());
        self::assertFalse(TransferStatus::Approved->stockHasMoved());
        self::assertTrue(TransferStatus::Dispatched->stockHasMoved());
        self::assertTrue(TransferStatus::Acknowledged->stockHasMoved());
    }

    public function test_a_transfer_cannot_be_cancelled_once_the_boxes_are_on_a_trolley(): void
    {
        self::assertTrue(TransferStatus::Ordered->isCancellable());
        self::assertTrue(TransferStatus::Approved->isCancellable());
        self::assertFalse(TransferStatus::Dispatched->isCancellable());
    }

    public function test_a_delivery_may_only_be_booked_against_an_approved_order(): void
    {
        // Receiving against a draft would let anybody bring stock in — and a
        // cost price with it — without anybody who may spend money agreeing.
        self::assertFalse(PurchaseOrderStatus::Draft->acceptsDeliveries());
        self::assertFalse(PurchaseOrderStatus::Submitted->acceptsDeliveries());
        self::assertTrue(PurchaseOrderStatus::Approved->acceptsDeliveries());
        self::assertTrue(PurchaseOrderStatus::PartReceived->acceptsDeliveries());
        self::assertFalse(PurchaseOrderStatus::Received->acceptsDeliveries());
    }

    public function test_only_a_draft_order_may_be_edited(): void
    {
        self::assertTrue(PurchaseOrderStatus::Draft->isEditable());
        self::assertFalse(PurchaseOrderStatus::Approved->isEditable());
    }
}
