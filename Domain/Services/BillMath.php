<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\Services;

use Plugins\Hospital\Domain\ValueObjects\BillItemType;
use Plugins\Hospital\Domain\ValueObjects\BillStatus;
use Plugins\Hospital\Domain\ValueObjects\Money;

/**
 * What a bill adds up to (FR-9.1), what is still owed (FR-9.2), and when it is
 * Cleared (FR-9.6).
 *
 * The totals are RECOMPUTED from the line items and the payment rows every time
 * they are needed, never incremented in place. The two are not the same thing:
 * an increment that runs twice, or a rollback that leaves the increment behind,
 * produces a balance nobody can trace back to anything. A sum over rows is
 * always explicable, and "every report in 8.2 gives totals that match a manual
 * count" (9.4) is a promise only a sum can keep.
 *
 * Voided lines and voided payments are excluded everywhere: 6.1 says records
 * are voided, not deleted, so every sum in this class has to step over them.
 */
final class BillMath
{
    /**
     * @param  list<array<string, mixed>> $items
     * @return Money
     */
    public static function total(array $items): Money
    {
        $total = Money::zero();

        foreach ($items as $item) {
            if (self::isVoided($item)) {
                continue;
            }

            $total = $total->plus(Money::of((int) ($item['line_total'] ?? 0)));
        }

        return $total;
    }

    /** @param list<array<string, mixed>> $payments */
    public static function paid(array $payments): Money
    {
        $paid = Money::zero();

        foreach ($payments as $payment) {
            if (self::isVoided($payment)) {
                continue;
            }

            $paid = $paid->plus(Money::of((int) ($payment['amount'] ?? 0)));
        }

        return $paid;
    }

    /**
     * What is still owed.
     *
     * Clamped at zero rather than going negative: an overpayment is change
     * handed back at the counter (FR-8.3), not a credit the hospital carries.
     * A negative balance would otherwise flow into the debtors report as money
     * owed TO a patient, which v1 has no concept of.
     */
    public static function balance(Money $total, Money $paid): Money
    {
        return $paid->isMoreThan($total) ? Money::zero() : $total->minus($paid);
    }

    public static function statusOf(Money $total, Money $paid, bool $voided = false): BillStatus
    {
        if ($voided) {
            return BillStatus::Voided;
        }

        if (!$total->isMoreThan($paid)) {
            // Covers the zero-total bill too: a visit that incurred no charge
            // is Cleared, not Open, and must not appear in the debtors list.
            return BillStatus::Cleared;
        }

        return $paid->isZero() ? BillStatus::Open : BillStatus::Partial;
    }

    /**
     * The split the daily and shift sales summary prints (8.2): "Cash received
     * by category: consultation, lab, procedures, medicine."
     *
     * Cash RECEIVED, not billed — so each category gets the share of the
     * payments that its lines represent. A part payment against a bill carrying
     * both a consultation and medicine is apportioned between them rather than
     * landing wholly on whichever line happens to be first.
     *
     * The last category absorbs the rounding remainder, so the four parts
     * always sum back to the exact cash taken. Three of them being a shilling
     * out is invisible; the total being a shilling out fails the 9.4 count.
     *
     * @param  list<array<string, mixed>> $items
     * @return array<string, int>  keyed by BillItemType value
     */
    public static function splitByCategory(array $items, Money $paid): array
    {
        $byType = [];

        foreach (BillItemType::cases() as $case) {
            $byType[$case->value] = 0;
        }

        $total = self::total($items)->amount;

        foreach ($items as $item) {
            if (self::isVoided($item)) {
                continue;
            }

            $type = (string) ($item['item_type'] ?? BillItemType::Service->value);

            if (!\array_key_exists($type, $byType)) {
                continue;
            }

            $byType[$type] += (int) ($item['line_total'] ?? 0);
        }

        if ($total <= 0 || $paid->isZero()) {
            return array_map(static fn(): int => 0, $byType);
        }

        $cash      = min($paid->amount, $total);
        $allocated = 0;
        $split     = [];
        $last      = null;

        foreach ($byType as $type => $charged) {
            if ($charged <= 0) {
                $split[$type] = 0;
                continue;
            }

            $share        = intdiv($charged * $cash, $total);
            $split[$type] = $share;
            $allocated   += $share;
            $last         = $type;
        }

        if ($last !== null) {
            $split[$last] += $cash - $allocated;
        }

        return $split;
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
