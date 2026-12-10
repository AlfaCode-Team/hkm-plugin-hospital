<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\Services;

/**
 * What a stay on the ward costs.
 *
 * THE RULE, STATED ONCE: A BED-DAY IS A NIGHT.
 * --------------------------------------------
 * For every midnight the patient is in the hospital, the bed they were in AT
 * that midnight is charged one day at its own rate. A stay that crosses no
 * midnight — admitted at 09:00, home by 18:00 — is charged exactly one day, at
 * the first bed's rate.
 *
 * Two alternatives were rejected, and both are the obvious ones:
 *
 *   "count calendar dates touched" charges two days for an overnight stay of
 *   fourteen hours and one day for a daytime stay of nine, which nobody can
 *   explain to a family at the cashier's window;
 *
 *   "count days per bed, minimum one each" double-charges the day a patient
 *   moves ward. A move at 14:00 would bill the general ward and the private
 *   room for the same Tuesday, and the patient would be paying to be in two
 *   places. That is the error this class exists to make impossible: the
 *   midnight belongs to exactly one assignment, so the day is charged once.
 *
 * A patient still on the ward is priced to NOW, so the ward board can show a
 * running balance. The same function prices the final bill at discharge, which
 * is what keeps the running figure and the printed one from disagreeing.
 *
 * Pure. No clock, no database — the instant is passed in, so the night-shift
 * boundary and a stay over a leap day are both testable without waiting.
 */
final class StayCalculator
{
    /**
     * Price a stay from its bed assignments.
     *
     * @param list<array{from_at: string, to_at: ?string, daily_rate: int|string, bed_label?: string, bed_id?: string}> $assignments
     * @param string $endOfStay 'Y-m-d H:i:s' — the discharge, or now for a live admission
     *
     * @return array{days: int, amount: int, lines: list<array{label: string, days: int, rate: int, amount: int}>}
     */
    public static function price(array $assignments, string $endOfStay): array
    {
        $segments = self::segments($assignments, $endOfStay);

        if ($segments === []) {
            return ['days' => 0, 'amount' => 0, 'lines' => []];
        }

        $nights = self::midnightsIn($segments, $endOfStay);

        // No midnight: a day case. One day, at the rate of the bed they were
        // put in — not the one they happened to be in when they left, which
        // for a same-day move would be the cheaper one half the time.
        if ($nights === []) {
            $first = $segments[0];

            return [
                'days'   => 1,
                'amount' => $first['rate'],
                'lines'  => [[
                    'label'  => $first['label'],
                    'days'   => 1,
                    'rate'   => $first['rate'],
                    'amount' => $first['rate'],
                ]],
            ];
        }

        /** @var array<int, array{label: string, days: int, rate: int, amount: int}> $byBed */
        $byBed = [];
        $order = [];

        foreach ($nights as $midnight) {
            $index = self::segmentAt($segments, $midnight);

            if ($index === null) {
                // A gap between assignments — the patient was in the building
                // with no bed recorded. Charging an unknown rate would invent
                // money; the night is counted by the caller's own records and
                // not by this one.
                continue;
            }

            $segment = $segments[$index];

            if (!isset($byBed[$index])) {
                $byBed[$index] = [
                    'label'  => $segment['label'],
                    'days'   => 0,
                    'rate'   => $segment['rate'],
                    'amount' => 0,
                ];
                $order[] = $index;
            }

            $byBed[$index]['days']++;
            $byBed[$index]['amount'] += $segment['rate'];
        }

        $lines  = array_values(array_map(static fn(int $i): array => $byBed[$i], $order));
        $days   = array_sum(array_column($lines, 'days'));
        $amount = array_sum(array_column($lines, 'amount'));

        return ['days' => (int) $days, 'amount' => (int) $amount, 'lines' => $lines];
    }

    /**
     * How far past the expected discharge a live admission has run.
     *
     * Zero when it is on time or early, so "over-stay" is simply the positive
     * ones — the list the system this replaces called `Over Stay Admissions`.
     */
    public static function overstayDays(?string $expectedDischargeOn, string $now): int
    {
        if ($expectedDischargeOn === null || trim($expectedDischargeOn) === '') {
            return 0;
        }

        $expected = self::midnightOf(substr(trim($expectedDischargeOn), 0, 10));
        $today    = self::midnightOf(substr($now, 0, 10));

        if ($expected === null || $today === null || $today <= $expected) {
            return 0;
        }

        return (int) $expected->diff($today)->days;
    }

    /**
     * Normalise the assignments into priced segments, in time order.
     *
     * @param  list<array<string, mixed>> $assignments
     * @return list<array{from: \DateTimeImmutable, to: \DateTimeImmutable, rate: int, label: string}>
     */
    private static function segments(array $assignments, string $endOfStay): array
    {
        $end = self::instant($endOfStay);

        if ($end === null) {
            return [];
        }

        $segments = [];

        foreach ($assignments as $assignment) {
            $from = self::instant((string) ($assignment['from_at'] ?? ''));

            if ($from === null) {
                continue;
            }

            $rawTo = $assignment['to_at'] ?? null;
            $to    = $rawTo === null || trim((string) $rawTo) === ''
                ? $end
                : self::instant((string) $rawTo) ?? $end;

            // An assignment left open past the discharge — the usual shape,
            // since closing the last bed and ending the stay are one act.
            if ($to > $end) {
                $to = $end;
            }

            if ($to < $from) {
                continue;
            }

            $segments[] = [
                'from'  => $from,
                'to'    => $to,
                'rate'  => max(0, (int) ($assignment['daily_rate'] ?? 0)),
                'label' => trim((string) ($assignment['bed_label'] ?? 'Bed')) ?: 'Bed',
            ];
        }

        usort($segments, static fn(array $a, array $b): int => $a['from'] <=> $b['from']);

        return $segments;
    }

    /**
     * Every midnight strictly after the stay began and at or before it ended.
     *
     * @param  list<array{from: \DateTimeImmutable, to: \DateTimeImmutable, rate: int, label: string}> $segments
     * @return list<\DateTimeImmutable>
     */
    private static function midnightsIn(array $segments, string $endOfStay): array
    {
        $start = $segments[0]['from'];
        $end   = self::instant($endOfStay) ?? $start;

        $midnights = [];
        $cursor    = $start->setTime(0, 0)->modify('+1 day');

        // A bounded loop: a stay longer than five years is a data error, not a
        // stay, and an unbounded one here would hang the request that found it.
        $guard = 0;

        while ($cursor <= $end && $guard++ < 1827) {
            $midnights[] = $cursor;
            $cursor      = $cursor->modify('+1 day');
        }

        return $midnights;
    }

    /**
     * Which assignment covered one instant.
     *
     * Half-open — `from <= t < to` — so the bed a patient LEFT at 14:00 and the
     * bed they arrived in at 14:00 cannot both claim the same moment. The last
     * segment is closed at its end, because the discharge instant belongs to
     * the bed they were discharged from.
     *
     * @param list<array{from: \DateTimeImmutable, to: \DateTimeImmutable, rate: int, label: string}> $segments
     */
    private static function segmentAt(array $segments, \DateTimeImmutable $at): ?int
    {
        $last = \count($segments) - 1;

        foreach ($segments as $i => $segment) {
            if ($at < $segment['from']) {
                continue;
            }

            if ($at < $segment['to'] || ($i === $last && $at <= $segment['to'])) {
                return $i;
            }
        }

        return null;
    }

    private static function instant(string $value): ?\DateTimeImmutable
    {
        $value = trim($value);

        if ($value === '') {
            return null;
        }

        try {
            return new \DateTimeImmutable($value);
        } catch (\Throwable) {
            return null;
        }
    }

    private static function midnightOf(string $date): ?\DateTimeImmutable
    {
        return self::instant($date)?->setTime(0, 0);
    }
}
