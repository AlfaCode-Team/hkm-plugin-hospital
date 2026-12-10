<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\Services;

/**
 * What is left of a package the patient has already paid for.
 *
 * Counted from the usage rows, never from a decremented column — the same
 * decision 6.2 makes for stock, for the same reason. A column somebody
 * decrements can disagree with the visits that actually happened, and the
 * patient is the one who finds out, at the desk, holding a receipt.
 *
 * `isUsable()` is deliberately THREE conditions rather than a status check:
 * a package can be marked active and still be unusable because the last item
 * was consumed this morning or it expired overnight. Trusting the status
 * alone means the status has to be kept right by every path that consumes a
 * line, and one of them eventually will not be.
 *
 * Pure.
 */
final class PackageBalance
{
    /**
     * Remaining quantity per item, keyed by "type:id".
     *
     * @param  list<array<string, mixed>> $items  what the package contains
     * @param  list<array<string, mixed>> $usage  what has been consumed
     * @return list<array<string, mixed>> each with allowed, used and remaining
     */
    public static function remaining(array $items, array $usage): array
    {
        $consumed = [];

        foreach ($usage as $row) {
            $key = self::key((string) ($row['item_type'] ?? ''), (string) ($row['item_id'] ?? ''));
            $consumed[$key] = ($consumed[$key] ?? 0) + max(0, (int) ($row['quantity'] ?? 0));
        }

        $out = [];

        foreach ($items as $item) {
            $key     = self::key((string) ($item['item_type'] ?? ''), (string) ($item['item_id'] ?? ''));
            $allowed = max(0, (int) ($item['quantity'] ?? 0));
            $used    = $consumed[$key] ?? 0;

            $out[] = [
                'itemType'    => (string) ($item['item_type'] ?? ''),
                'itemId'      => (string) ($item['item_id'] ?? ''),
                'description' => (string) ($item['description'] ?? ''),
                'allowed'     => $allowed,
                'used'        => $used,
                // Never negative. An over-consumed line is a data problem to
                // report, not a credit to carry into the next line.
                'remaining'   => max(0, $allowed - $used),
            ];
        }

        return $out;
    }

    /**
     * How many of this item the package will still cover.
     *
     * @param list<array<string, mixed>> $remaining from {@see remaining()}
     */
    public static function covers(array $remaining, string $itemType, string $itemId): int
    {
        foreach ($remaining as $line) {
            if (self::key($line['itemType'], $line['itemId']) === self::key($itemType, $itemId)) {
                return (int) $line['remaining'];
            }
        }

        // Not in the package at all. Charged normally, which is correct: a
        // package covers what it lists and nothing else.
        return 0;
    }

    /**
     * Is this item in the package at all?
     *
     * Separate from {@see covers()} because the two zeroes mean opposite
     * things to the person at the desk: "your package does not include a
     * scan" is a conversation about what was bought, and "you have used all
     * four visits" is a conversation about what is left. One message for both
     * makes the clerk argue the wrong case.
     *
     * @param list<array<string, mixed>> $remaining
     */
    public static function includes(array $remaining, string $itemType, string $itemId): bool
    {
        foreach ($remaining as $line) {
            if (self::key($line['itemType'], $line['itemId']) === self::key($itemType, $itemId)) {
                return true;
            }
        }

        return false;
    }

    /** Has everything in it been consumed? */
    public static function isExhausted(array $remaining): bool
    {
        if ($remaining === []) {
            return true;
        }

        foreach ($remaining as $line) {
            if ((int) $line['remaining'] > 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * Why this package cannot be used today, or null if it can.
     *
     * @param array<string, mixed>       $package
     * @param list<array<string, mixed>> $remaining
     */
    public static function refuse(array $package, array $remaining, string $today): ?string
    {
        $status = strtolower(trim((string) ($package['status'] ?? 'active')));

        if ($status === 'exited') {
            return 'That package was closed.';
        }

        if (self::hasExpired($package['expires_on'] ?? null, $today)) {
            return sprintf('That package expired on %s.', substr((string) $package['expires_on'], 0, 10));
        }

        if (self::isExhausted($remaining)) {
            return 'That package has been fully used.';
        }

        return null;
    }

    /**
     * Is it good today?
     *
     * A package is good THROUGH its expiry date, like a batch and like an
     * insurance card: "expires 2026-12-31" means all of the 31st.
     */
    public static function hasExpired(mixed $expiresOn, string $today): bool
    {
        $date = trim((string) ($expiresOn ?? ''));

        if ($date === '') {
            return false;   // no expiry: a dental package sold as "five cleanings, no expiry"
        }

        return substr($date, 0, 10) < substr($today, 0, 10);
    }

    /**
     * What the hospital owes back if the patient walks away mid-course.
     *
     * Pro rata on what is LEFT, by value of the lines rather than by count:
     * a package of one expensive scan and four cheap visits is not 80% unused
     * because four of its five lines are unused.
     *
     * @param list<array<string, mixed>> $remaining each with a `unitPrice`
     */
    public static function refundDue(int $pricePaid, array $remaining): int
    {
        $totalValue = 0;
        $leftValue  = 0;

        foreach ($remaining as $line) {
            $price       = max(0, (int) ($line['unitPrice'] ?? 0));
            $totalValue += $price * (int) $line['allowed'];
            $leftValue  += $price * (int) $line['remaining'];
        }

        if ($totalValue <= 0 || $leftValue <= 0) {
            return 0;
        }

        // Rounded DOWN. Rounding a refund up gives away money on every exit,
        // and the shilling belongs to the hospital that carried the risk.
        return (int) floor($pricePaid * $leftValue / $totalValue);
    }

    private static function key(string $type, string $id): string
    {
        return strtolower(trim($type)) . ':' . strtolower(trim($id));
    }
}
