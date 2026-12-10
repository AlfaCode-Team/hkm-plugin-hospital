<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\Services;

/**
 * Which batch to take the medicine from, and whether it should be taken at all.
 *
 * FIRST EXPIRY, FIRST OUT — not first in, first out.
 * --------------------------------------------------
 * The two are different whenever a later delivery has a shorter life, which
 * happens constantly: a supplier clears stock that is close to dating. FIFO
 * would leave the short-dated boxes at the back of the shelf until they are
 * waste, and the hospital would throw away medicine it had already paid for
 * while dispensing from a batch good for another two years.
 *
 * A batch with NO expiry sorts LAST. It cannot be thrown away by a date, so
 * nothing is lost by keeping it, and everything with a deadline goes first.
 *
 * Pure. The batches and today's date are passed in.
 */
final class BatchPicker
{
    /**
     * Take $quantity across the batches, soonest to expire first.
     *
     * @param  list<array<string, mixed>> $batches  each with id, on_hand, expires_on, is_quarantined
     * @return array{picks: list<array{batch_id: string, quantity: int, expires_on: ?string}>, short: int}
     */
    public static function pick(array $batches, int $quantity, string $today): array
    {
        $quantity = max(0, $quantity);
        $picks    = [];
        $left     = $quantity;

        foreach (self::usable($batches, $today) as $batch) {
            if ($left <= 0) {
                break;
            }

            $available = max(0, (int) ($batch['on_hand'] ?? 0));

            if ($available === 0) {
                continue;
            }

            $take = min($left, $available);

            $picks[] = [
                'batch_id'   => (string) $batch['id'],
                'quantity'   => $take,
                'expires_on' => $batch['expires_on'] === null ? null : (string) $batch['expires_on'],
            ];

            $left -= $take;
        }

        // `short` is what the batches could NOT cover. The caller decides
        // whether that is a refusal or an untracked medicine being dispensed
        // normally — this function does not know which.
        return ['picks' => $picks, 'short' => $left];
    }

    /**
     * The batches that may be dispensed, in the order they should be used.
     *
     * @param  list<array<string, mixed>> $batches
     * @return list<array<string, mixed>>
     */
    public static function usable(array $batches, string $today): array
    {
        $usable = array_values(array_filter($batches, static function (array $batch) use ($today): bool {
            if (self::truthy($batch['is_quarantined'] ?? false)) {
                return false;
            }

            return !self::hasExpired($batch['expires_on'] ?? null, $today);
        }));

        usort($usable, static function (array $a, array $b): int {
            $ae = trim((string) ($a['expires_on'] ?? ''));
            $be = trim((string) ($b['expires_on'] ?? ''));

            // No expiry sorts LAST: it cannot be lost to a date.
            if ($ae === '' && $be === '') {
                return 0;
            }

            if ($ae === '') {
                return 1;
            }

            if ($be === '') {
                return -1;
            }

            return $ae <=> $be;
        });

        return $usable;
    }

    /**
     * Has a batch passed its expiry?
     *
     * A batch is good THROUGH its expiry date — "expires 2026-12-31" means it
     * may be used all of the 31st. Comparing as instants would refuse it from
     * one minute past midnight on the day it is still good, and a pharmacy
     * that has been told the stock is expired does not dispense it.
     */
    public static function hasExpired(mixed $expiresOn, string $today): bool
    {
        $date = trim((string) ($expiresOn ?? ''));

        if ($date === '') {
            return false;
        }

        return substr($date, 0, 10) < substr($today, 0, 10);
    }

    /**
     * How many days until a batch expires. Negative when it already has, null
     * when it never will.
     */
    public static function daysUntilExpiry(mixed $expiresOn, string $today): ?int
    {
        $date = trim((string) ($expiresOn ?? ''));

        if ($date === '') {
            return null;
        }

        try {
            $expiry = new \DateTimeImmutable(substr($date, 0, 10));
            $now    = new \DateTimeImmutable(substr($today, 0, 10));
        } catch (\Throwable) {
            return null;
        }

        $diff = (int) $now->diff($expiry)->days;

        return $expiry < $now ? -$diff : $diff;
    }

    /**
     * Should this batch be flagged on the expiry report?
     *
     * @param array<string, mixed> $batch
     */
    public static function isExpiringSoon(array $batch, string $today, int $withinDays = 90): bool
    {
        $days = self::daysUntilExpiry($batch['expires_on'] ?? null, $today);

        return $days !== null && $days <= max(0, $withinDays);
    }

    private static function truthy(mixed $value): bool
    {
        return \in_array($value, [true, 1, '1', 't', 'true', 'y'], true);
    }
}
