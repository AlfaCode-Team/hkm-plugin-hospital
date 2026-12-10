<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\Services;

use Plugins\Hospital\Domain\ValueObjects\ShiftType;

/**
 * SRS 3.3: which shift a moment belongs to, and which DATE that shift carries.
 *
 * "A night shift that crosses midnight is one shift with one date: the date it
 * started."
 *
 * That single sentence is the only hard part of this file, and it is the reason
 * it is a class rather than a `date('H') >= 20` in three controllers. At 02:00
 * on the 5th the staff on duty came in at 20:00 on the 4th. Their shift is the
 * NIGHT shift of the 4th. A sale they ring up at 02:00 belongs on the 4th's
 * cash reconciliation, or the count will not balance and nobody will be able to
 * say why — the money is all there, it is simply filed under the wrong day.
 *
 * Both boundaries come from settings (3.3: "editable in settings"), so a
 * hospital that runs 07:00/19:00 changes two rows and every report follows.
 */
final readonly class ShiftWindow
{
    private function __construct(
        /** Minutes past midnight at which the DAY shift begins. */
        public int $dayStartsAt,
        /** Minutes past midnight at which the NIGHT shift begins. */
        public int $nightStartsAt,
    ) {
    }

    /**
     * @param string $dayStart   'HH:MM', default 08:00
     * @param string $nightStart 'HH:MM', default 20:00
     * @throws \DomainException
     */
    public static function of(string $dayStart = '08:00', string $nightStart = '20:00'): self
    {
        $day   = self::minutes($dayStart, 'day shift start');
        $night = self::minutes($nightStart, 'night shift start');

        if ($day === $night) {
            throw new \DomainException('The day and night shifts cannot begin at the same time.');
        }

        return new self($day, $night);
    }

    /** Which shift is running at this instant. */
    public function typeAt(\DateTimeImmutable $at): ShiftType
    {
        $minute = ((int) $at->format('G')) * 60 + (int) $at->format('i');

        // Written as "is it inside the day window", because the day window is
        // the one that never wraps around midnight in a sane configuration,
        // and the night is then simply everything else. Testing for the night
        // first would need the wrap handled explicitly in two places.
        $inDay = $this->dayStartsAt < $this->nightStartsAt
            ? ($minute >= $this->dayStartsAt && $minute < $this->nightStartsAt)
            : ($minute >= $this->dayStartsAt || $minute < $this->nightStartsAt);

        return $inDay ? ShiftType::Day : ShiftType::Night;
    }

    /**
     * The business date this instant is filed under — Y-m-d.
     *
     * Equal to the calendar date except in the small hours of a night shift,
     * where it is the previous day: the day that shift STARTED.
     */
    public function businessDate(\DateTimeImmutable $at): string
    {
        $minute = ((int) $at->format('G')) * 60 + (int) $at->format('i');

        $beforeTheDayBegan = $this->typeAt($at) === ShiftType::Night
            && $this->dayStartsAt < $this->nightStartsAt
            && $minute < $this->dayStartsAt;

        return $beforeTheDayBegan
            ? $at->modify('-1 day')->format('Y-m-d')
            : $at->format('Y-m-d');
    }

    /**
     * The window a given shift covers, as two instants.
     *
     * Reports take a date and a shift and need the exact span to sum over; the
     * night's span ENDS on the following calendar day, which is the whole point.
     *
     * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable} [start, end) — end exclusive
     */
    public function spanOf(string $businessDate, ShiftType $type, \DateTimeZone $zone): array
    {
        $midnight = new \DateTimeImmutable($businessDate . ' 00:00:00', $zone);

        if ($type === ShiftType::Day) {
            return [
                $midnight->modify(sprintf('+%d minutes', $this->dayStartsAt)),
                $midnight->modify(sprintf('+%d minutes', $this->nightStartsAt)),
            ];
        }

        return [
            $midnight->modify(sprintf('+%d minutes', $this->nightStartsAt)),
            $midnight->modify('+1 day')->modify(sprintf('+%d minutes', $this->dayStartsAt)),
        ];
    }

    /** @throws \DomainException */
    private static function minutes(string $clock, string $what): int
    {
        if (preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', trim($clock), $m) !== 1) {
            throw new \DomainException(sprintf('The %s must be written as HH:MM, 24-hour.', $what));
        }

        return ((int) $m[1]) * 60 + (int) $m[2];
    }
}
