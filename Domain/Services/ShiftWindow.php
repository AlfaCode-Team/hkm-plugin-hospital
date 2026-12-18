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

    /**
     * When a shift row OUGHT to have been closed, and whether it is late.
     *
     * ── THE DEADLINE IS THE WINDOW'S END, OR THE EXTENSION IF THERE IS ONE ───
     * "Automatically close the day shift at 6:00 PM. Allow authorized staff to
     * extend the shift." So there are two answers and the later one wins: the
     * end of the shift's own span, and whatever a supervisor granted on top.
     *
     * An extension EARLIER than the window's end is ignored rather than
     * honoured. A supervisor cannot shorten a shift by granting it — closing a
     * till early is the cashier's own `close`, with a count, and a deadline
     * that moved backwards would auto-close a drawer somebody is still using.
     *
     * ── IT TAKES THE ROW, NOT A SHIFT OBJECT ────────────────────────────────
     * There is no Shift entity in this module; `hms_shifts` rows travel as
     * arrays through the service and the sync. Rather than invent one for this,
     * the rule reads the three columns it needs and says so in the signature.
     *
     * @param  string      $businessDate  Y-m-d, the date the shift is filed under
     * @param  string|null $extendedUntil 'Y-m-d H:i:s', or null for none
     * @return \DateTimeImmutable  the instant the shift stops being allowed open
     */
    public function mustCloseBy(
        string $businessDate,
        ShiftType $type,
        \DateTimeZone $zone,
        ?string $extendedUntil = null,
    ): \DateTimeImmutable {
        [, $end] = $this->spanOf($businessDate, $type, $zone);

        if ($extendedUntil === null || trim($extendedUntil) === '') {
            return $end;
        }

        try {
            $granted = new \DateTimeImmutable($extendedUntil, $zone);
        } catch (\Throwable) {
            // An unparseable stamp is treated as no extension. The alternative
            // — throwing — would make one bad row stop the sweep closing every
            // other till in the hospital.
            return $end;
        }

        return $granted > $end ? $granted : $end;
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
