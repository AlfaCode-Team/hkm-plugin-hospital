<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\Services;

/**
 * Due dates and gestational age.
 *
 * THE RULE, STATED ONCE: THE DUE DATE IS STORED, AND AGE IS READ FROM IT.
 * -----------------------------------------------------------------------
 * Naegele's rule, as this facility uses it, gives the estimated date of
 * delivery as the last menstrual period plus 280 days. That is computed ONCE,
 * when the pregnancy is opened, and stored on the pregnancy. A dating scan
 * that revises the date replaces the stored value and keeps the old one.
 *
 * Every gestational age the system shows, or writes on an antenatal contact,
 * is worked out from the STORED due date by {@see ageAt()}. Nothing ever
 * recomputes it from the LMP at read time. The reason is not tidiness: two
 * screens that each derive age from the LMP disagree the moment somebody
 * revises the date by scan, and a midwife who sees "32 weeks" on the register
 * and "33 weeks" on the ward board does not know which to believe.
 *
 * A DUE DATE IS NOT DATED FROM THE CALENDAR
 * -----------------------------------------
 * 280 days is an offset, not a calendar rule. "Same date, nine months later,
 * plus a week" moves the answer by a day for some LMPs, and a rule that gives
 * different answers depending on which month the LMP fell in is one a clinician
 * cannot check by counting on their fingers.
 *
 * Pure. No clock and no database: "today" is passed in.
 */
final class Gestation
{
    /** LMP to estimated date of delivery, in days. */
    public const int PREGNANCY_DAYS = 280;

    /** 42 completed weeks. Past this the pregnancy is overdue, not "37 weeks". */
    public const int OVERDUE_DAYS = 294;

    /**
     * A dating scan may move the due date by this much either way from the
     * LMP-derived one. Eight weeks is well outside what a scan legitimately
     * revises (ACOG's thresholds are days, not weeks, from the first trimester
     * on), so a date outside it is almost always a mistyped one, and the
     * refusal says so. It is a sanity bound, not a clinical threshold.
     */
    public const int REVISION_BAND_DAYS = 56;

    /** The LMP-derived date, as Y-m-d. */
    public static function dueDateFromLmp(string $lmp): string
    {
        return (new \DateTimeImmutable($lmp))->modify('+' . self::PREGNANCY_DAYS . ' days')->format('Y-m-d');
    }

    /**
     * Gestational age on a given day, from the STORED due date.
     *
     * Returns null before the pregnancy could have begun (more than 280 days
     * before the due date), because a negative age is a bug to surface, not a
     * number to print.
     *
     * @return array{weeks: int, days: int, totalDays: int, trimester: int, overdue: bool}|null
     */
    public static function ageAt(string $on, string $dueDate): ?array
    {
        $daysToDue = self::daysBetween($on, $dueDate);
        $total     = self::PREGNANCY_DAYS - $daysToDue;

        if ($total < 0) {
            return null;
        }

        $weeks = intdiv($total, 7);

        return [
            'weeks'     => $weeks,
            'days'      => $total % 7,
            'totalDays' => $total,
            'trimester' => self::trimester($weeks),
            'overdue'   => $total > self::OVERDUE_DAYS,
        ];
    }

    /** 1, 2 or 3. */
    public static function trimester(int $weeks): int
    {
        return match (true) {
            $weeks < 14 => 1,
            $weeks < 28 => 2,
            default     => 3,
        };
    }

    /**
     * The earliest and latest due date a dating scan may give, as Y-m-d.
     *
     * With an LMP the band is the LMP-derived date plus or minus the revision
     * band. Without one there is no anchor, so the band is a year of plausible
     * dates either side of today: enough for a woman who only knows she is
     * "about eight months", and nothing that is obviously wrong.
     *
     * @return array{min: string, max: string}
     */
    public static function revisionBand(?string $lmp, string $today): array
    {
        if ($lmp !== null) {
            $anchor = self::dueDateFromLmp($lmp);

            return [
                'min' => (new \DateTimeImmutable($anchor))->modify('-' . self::REVISION_BAND_DAYS . ' days')->format('Y-m-d'),
                'max' => (new \DateTimeImmutable($anchor))->modify('+' . self::REVISION_BAND_DAYS . ' days')->format('Y-m-d'),
            ];
        }

        return [
            'min' => (new \DateTimeImmutable($today))->modify('-' . self::OVERDUE_DAYS . ' days')->format('Y-m-d'),
            'max' => (new \DateTimeImmutable($today))->modify('+' . self::OVERDUE_DAYS . ' days')->format('Y-m-d'),
        ];
    }

    /** Signed whole days from $from to $to. Both are Y-m-d. */
    public static function daysBetween(string $from, string $to): int
    {
        return (int) (new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->format('%r%a');
    }
}
