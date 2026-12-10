<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\Services;

use Plugins\Hospital\Domain\ValueObjects\Money;
use Plugins\Hospital\Domain\ValueObjects\StockMovementType;

/**
 * Stock on hand, from the movement log and nothing else.
 *
 * SRS 6.2: "Stock on hand for a medicine is calculated from stock_movement.
 * Do not store a separately editable quantity." SYNC-8 says the same thing from
 * the other direction: movements sync as events, never as an overwritten
 * quantity, "so totals stay correct".
 *
 * Both sentences describe one decision. A quantity column would have to be kept
 * in step with the log by every writer, offline, on four machines, and the
 * first time it slipped there would be no way to tell which number was the
 * truth. A sum has no such failure mode; it is slower, and it is right.
 */
final class StockLedger
{
    /**
     * @param list<array<string, mixed>> $movements  rows of hms_stock_movements
     */
    public static function onHand(array $movements): int
    {
        $quantity = 0;

        foreach ($movements as $movement) {
            if (self::isVoided($movement)) {
                continue;
            }

            $type = StockMovementType::tryFrom((string) ($movement['type'] ?? ''));

            if ($type === null) {
                continue;
            }

            $amount = (int) ($movement['quantity'] ?? 0);

            // An Adjust carries its own sign (see StockMovementType::direction);
            // everything else is recorded as a positive count and given its
            // direction here.
            $quantity += $type === StockMovementType::Adjust
                ? $amount
                : $type->direction() * abs($amount);
        }

        return $quantity;
    }

    /**
     * The value of what is on the shelf, at what it COST (8.2, stock status
     * report: "Quantity on hand, stock value").
     *
     * Valued at buying price, not selling price. Stock is not revenue until it
     * is sold, and a stock report valued at retail inflates the hospital's
     * assets by its entire margin.
     */
    public static function value(int $onHand, Money $buyPrice): Money
    {
        return $onHand <= 0 ? Money::zero() : $buyPrice->times($onHand);
    }

    /** FR-7.4: "a low-stock list when quantity is at or below the reorder level". */
    public static function isLow(int $onHand, int $reorderLevel): bool
    {
        return $reorderLevel > 0 && $onHand <= $reorderLevel;
    }

    /**
     * FR-7.6: "Must block a sale that exceeds available stock, unless an admin
     * allows negative stock in settings."
     *
     * Returns the refusal in words, or null when the sale may proceed. The
     * message names both numbers, because the attendant's next action depends
     * on how far short it is.
     */
    public static function refuseSale(string $medicine, int $wanted, int $onHand, bool $allowNegative): ?string
    {
        if ($wanted <= 0) {
            return 'The quantity sold must be at least one.';
        }

        if ($allowNegative || $wanted <= $onHand) {
            return null;
        }

        return sprintf(
            '%s: only %d in stock, %d requested. Receive stock first, or ask an administrator to allow negative stock.',
            $medicine,
            max(0, $onHand),
            $wanted,
        );
    }

    private static function isVoided(array $row): bool
    {
        $flag = $row['is_voided'] ?? false;

        if (\is_string($flag)) {
            return !\in_array(strtolower(trim($flag)), ['', '0', 'f', 'false', 'no'], true);
        }

        return (bool) $flag;
    }
}
