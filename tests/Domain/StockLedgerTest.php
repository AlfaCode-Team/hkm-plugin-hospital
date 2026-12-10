<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Domain;

use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Domain\Services\StockLedger;
use Plugins\Hospital\Domain\ValueObjects\Money;
use Plugins\Hospital\Domain\ValueObjects\StockMovementType;

/**
 * SRS 5.7, and 6.2's closing line: "Stock on hand for a medicine is calculated
 * from stock_movement. Do not store a separately editable quantity."
 */
final class StockLedgerTest extends TestCase
{
    private function movement(string $type, int $quantity, bool $voided = false): array
    {
        return ['type' => $type, 'quantity' => $quantity, 'is_voided' => $voided];
    }

    public function test_on_hand_is_the_sum_of_the_movements(): void
    {
        $movements = [
            $this->movement('opening', 100),
            $this->movement('receive', 50),
            $this->movement('sale', 30),
            $this->movement('sale', 20),
        ];

        self::assertSame(100, StockLedger::onHand($movements));
    }

    public function test_an_adjustment_carries_its_own_sign(): void
    {
        // FR-7.5 covers damage and loss (down) and a correction after a
        // stock-take (up). Forcing one direction would make a count that nets
        // to zero two rows to get right.
        self::assertSame(90, StockLedger::onHand([
            $this->movement('opening', 100),
            $this->movement('adjust', -10),
        ]));

        self::assertSame(110, StockLedger::onHand([
            $this->movement('opening', 100),
            $this->movement('adjust', 10),
        ]));
    }

    public function test_a_voided_sale_puts_the_stock_back(): void
    {
        // FR-8.5: "stock is restored on void." As its own movement, never by
        // deleting the sale's — the log is what syncs (SYNC-8).
        $movements = [
            $this->movement('opening', 100),
            $this->movement('sale', 30, voided: true),
            $this->movement('void', 30),
        ];

        self::assertSame(130, StockLedger::onHand($movements));
    }

    public function test_a_sale_recorded_as_a_negative_still_subtracts(): void
    {
        // Defensive: an imported or hand-written row with the sign already
        // applied must not add stock back.
        self::assertSame(70, StockLedger::onHand([
            $this->movement('opening', 100),
            $this->movement('sale', -30),
        ]));
    }

    public function test_an_unknown_movement_type_is_ignored_rather_than_guessed(): void
    {
        self::assertSame(100, StockLedger::onHand([
            $this->movement('opening', 100),
            $this->movement('teleported', 500),
        ]));
    }

    public function test_stock_is_valued_at_cost_not_at_retail(): void
    {
        // Valuing at the selling price inflates the hospital's assets by its
        // entire margin. Stock is not revenue until it is sold.
        self::assertSame(50000, StockLedger::value(100, Money::of(500))->amount);
        self::assertSame(0, StockLedger::value(-5, Money::of(500))->amount);
    }

    public function test_low_stock_is_at_or_below_the_reorder_level(): void
    {
        self::assertTrue(StockLedger::isLow(10, 10));
        self::assertTrue(StockLedger::isLow(3, 10));
        self::assertFalse(StockLedger::isLow(11, 10));

        // A reorder level of zero means "not tracked", not "always low".
        self::assertFalse(StockLedger::isLow(0, 0));
    }

    public function test_a_sale_beyond_the_shelf_is_refused_with_both_numbers(): void
    {
        $refusal = StockLedger::refuseSale('Paracetamol 500mg', 10, 3, allowNegative: false);

        self::assertNotNull($refusal);
        self::assertStringContainsString('only 3 in stock', $refusal);
        self::assertStringContainsString('10 requested', $refusal);
    }

    public function test_an_admin_may_allow_negative_stock(): void
    {
        // FR-7.6: "unless an admin allows negative stock in settings."
        self::assertNull(StockLedger::refuseSale('Paracetamol', 10, 3, allowNegative: true));
    }

    public function test_a_sale_of_nothing_is_refused_either_way(): void
    {
        self::assertNotNull(StockLedger::refuseSale('Paracetamol', 0, 100, allowNegative: true));
    }

    public function test_the_direction_table_matches_the_types(): void
    {
        self::assertSame(1, StockMovementType::Receive->direction());
        self::assertSame(-1, StockMovementType::Sale->direction());
        self::assertSame(0, StockMovementType::Adjust->direction(), 'an adjust is signed by its quantity');
        self::assertTrue(StockMovementType::Adjust->requiresReason());
        self::assertFalse(StockMovementType::Receive->requiresReason());
    }
}
