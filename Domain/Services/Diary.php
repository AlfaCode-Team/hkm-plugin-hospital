<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\Services;

use Plugins\Hospital\Domain\ValueObjects\AppointmentStatus;

/**
 * The rules of the appointment book.
 *
 * INTERVALS ARE HALF-OPEN: [start, end). A clinic that runs 09:00–09:30 and
 * 09:30–10:00 has two appointments and no clash, which is the whole point of
 * a thirty-minute slot. A closed comparison would report every consecutive
 * pair in the day as a double booking, and a clerk who is told that about
 * every booking stops reading the warnings.
 *
 * Pure: the existing bookings and the instant are passed in. No clock.
 */
final class Diary
{
    /** Do two half-open intervals overlap? */
    public static function overlaps(string $aStart, string $aEnd, string $bStart, string $bEnd): bool
    {
        $a1 = self::at($aStart);
        $a2 = self::at($aEnd);
        $b1 = self::at($bStart);
        $b2 = self::at($bEnd);

        if ($a1 === null || $a2 === null || $b1 === null || $b2 === null) {
            return false;
        }

        return $a1 < $b2 && $b1 < $a2;
    }

    /**
     * Why this slot cannot be booked, or null if it can.
     *
     * @param list<array<string, mixed>> $existing this staff member's bookings
     *                                             that already hold a slot
     */
    public static function refuse(array $existing, string $startsAt, string $endsAt, ?string $ignoreId = null): ?string
    {
        $start = self::at($startsAt);
        $end   = self::at($endsAt);

        if ($start === null || $end === null) {
            return 'That is not a time I can read.';
        }

        if ($end <= $start) {
            return 'An appointment has to end after it starts.';
        }

        foreach ($existing as $booking) {
            if ($ignoreId !== null && (string) ($booking['id'] ?? '') === $ignoreId) {
                continue;
            }

            $status = AppointmentStatus::tryFrom(strtolower(trim((string) ($booking['status'] ?? 'booked'))))
                ?? AppointmentStatus::Booked;

            if (!$status->holdsASlot()) {
                continue;
            }

            if (self::overlaps($startsAt, $endsAt, (string) $booking['starts_at'], (string) $booking['ends_at'])) {
                return sprintf(
                    'That clashes with an appointment at %s.',
                    substr((string) $booking['starts_at'], 11, 5),
                );
            }
        }

        return null;
    }

    /**
     * Has a booking been missed?
     *
     * The grace period is what stops the clinic marking somebody a no-show
     * while they are still parking. It is counted from the START of the slot,
     * because a patient who arrives at the end of a thirty-minute appointment
     * has still missed it.
     */
    public static function isMissed(string $startsAt, string $now, int $graceMinutes = 30): bool
    {
        $start = self::at($startsAt);
        $at    = self::at($now);

        if ($start === null || $at === null) {
            return false;
        }

        return $at > $start->modify('+' . max(0, $graceMinutes) . ' minutes');
    }

    /**
     * Whole days of leave, counting both ends.
     *
     * A single-day absence is one day, not zero. This is the arithmetic
     * everybody gets wrong once, and the person it shortchanges is always the
     * member of staff.
     */
    public static function leaveDays(string $from, string $to): int
    {
        $a = self::at($from);
        $b = self::at($to);

        if ($a === null || $b === null || $b < $a) {
            return 0;
        }

        return (int) $a->setTime(0, 0)->diff($b->setTime(0, 0))->days + 1;
    }

    /**
     * Do two leave requests cover any of the same days?
     *
     * Inclusive at both ends, unlike an appointment — leave is counted in
     * whole days and two requests that share a single day are a clash.
     */
    public static function leaveClashes(string $aFrom, string $aTo, string $bFrom, string $bTo): bool
    {
        return $aFrom <= $bTo && $bFrom <= $aTo;
    }

    private static function at(string $value): ?\DateTimeImmutable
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
}
