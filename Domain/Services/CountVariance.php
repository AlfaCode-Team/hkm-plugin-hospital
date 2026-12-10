<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\Services;

/**
 * What a stock take found.
 *
 * The variance is `counted − system`, so a NEGATIVE number is stock the
 * hospital believed it had and does not: loss, theft, breakage, or a sale
 * somebody forgot to record. That sign convention is fixed here because it is
 * the one everybody reverses at least once, and a report that shows losses as
 * gains is worse than no report.
 *
 * Valued at COST, for the same reason the stock report is: medicine that has
 * gone missing has cost the hospital what it paid, not what it hoped to sell
 * it for.
 */
final class CountVariance
{
    /**
     * @param  list<array<string, mixed>> $lines  system_quantity, counted_quantity, unit_cost
     * @return array{lines: int, counted: int, variance: int, shortage: int, surplus: int, value: int, lossValue: int}
     */
    public static function summarise(array $lines): array
    {
        $variance  = 0;
        $shortage  = 0;
        $surplus   = 0;
        $value     = 0;
        $lossValue = 0;
        $counted   = 0;

        foreach ($lines as $line) {
            $delta = self::varianceOf($line);
            $cost  = max(0, (int) ($line['unit_cost'] ?? 0));

            $variance += $delta;
            $value    += $delta * $cost;
            $counted  += max(0, (int) ($line['counted_quantity'] ?? 0));

            if ($delta < 0) {
                $shortage  += -$delta;
                $lossValue += -$delta * $cost;
            } elseif ($delta > 0) {
                $surplus += $delta;
            }
        }

        return [
            'lines'     => \count($lines),
            'counted'   => $counted,
            'variance'  => $variance,
            'shortage'  => $shortage,
            'surplus'   => $surplus,
            'value'     => $value,
            // Reported separately because it is the figure a manager acts on.
            // A net value near zero can hide a large loss cancelled out by a
            // large surplus, which is two mistakes rather than none.
            'lossValue' => $lossValue,
        ];
    }

    /** @param array<string, mixed> $line */
    public static function varianceOf(array $line): int
    {
        return (int) ($line['counted_quantity'] ?? 0) - (int) ($line['system_quantity'] ?? 0);
    }

    /**
     * Is this line worth a second pair of eyes before the adjustment posts?
     *
     * Either a big proportion of the stock or a big sum of money. Both, because
     * five missing boxes of gloves and one missing vial of a costly drug are
     * each worth asking about and neither threshold catches both.
     *
     * @param array<string, mixed> $line
     */
    public static function needsReview(array $line, int $valueThreshold = 100_000, float $ratioThreshold = 0.1): bool
    {
        $delta  = self::varianceOf($line);
        $system = (int) ($line['system_quantity'] ?? 0);

        if ($delta === 0) {
            return false;
        }

        if (abs($delta) * max(0, (int) ($line['unit_cost'] ?? 0)) >= $valueThreshold) {
            return true;
        }

        // Stock the system thought was zero, and is not, is always worth a
        // look: it means a delivery never got booked in.
        if ($system <= 0) {
            return true;
        }

        return abs($delta) / $system >= $ratioThreshold;
    }
}
