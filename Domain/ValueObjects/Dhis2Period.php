<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\ValueObjects;

/**
 * One reporting period, in DHIS2's own notation, with the dates it covers.
 *
 * THE NOTATION IS DHIS2'S, NOT OURS
 *   monthly    YYYYMM        202612  — December 2026
 *   quarterly  YYYYQn        2026Q4  — October to December 2026
 *   weekly     YYYYWn        2026W50 — the ISO week (Monday to Sunday)
 *
 * ASSUMPTION, NOT VERIFIED AGAINST A LIVE INSTANCE: weekly periods are taken as
 * ISO-8601 weeks starting on a Monday. DHIS2's own period calendar is the
 * authority; confirm the first and last weeks of a year against it before the
 * first weekly return is sent.
 */
final readonly class Dhis2Period
{
    private function __construct(
        public Dhis2PeriodType $type,
        public string $code,
        public string $from,
        public string $to,
    ) {
    }

    /**
     * @throws \DomainException  the text is not a period of this type, or names a week that does not exist
     */
    public static function parse(Dhis2PeriodType $type, string $raw): self
    {
        $code = strtoupper(trim($raw));

        return match ($type) {
            Dhis2PeriodType::Monthly   => self::monthly($code),
            Dhis2PeriodType::Quarterly => self::quarterly($code),
            Dhis2PeriodType::Weekly    => self::weekly($code),
        };
    }

    /** The period of this type that contains the given day (Y-m-d). */
    public static function containing(Dhis2PeriodType $type, string $day): self
    {
        $date    = new \DateTimeImmutable($day);
        $quarter = intdiv((int) $date->format('n') - 1, 3) + 1;

        return match ($type) {
            Dhis2PeriodType::Monthly   => self::monthly($date->format('Ym')),
            Dhis2PeriodType::Quarterly => self::quarterly($date->format('Y') . 'Q' . $quarter),
            Dhis2PeriodType::Weekly    => self::weekly($date->format('o') . 'W' . $date->format('W')),
        };
    }

    private static function monthly(string $code): self
    {
        if (preg_match('/^(\d{4})(0[1-9]|1[0-2])$/', $code, $m) !== 1) {
            throw new \DomainException('A monthly period is written as YYYYMM, for example 202612.');
        }

        $first = new \DateTimeImmutable(sprintf('%s-%s-01', $m[1], $m[2]));

        return new self(
            Dhis2PeriodType::Monthly,
            $m[1] . $m[2],
            $first->format('Y-m-d'),
            $first->modify('last day of this month')->format('Y-m-d'),
        );
    }

    private static function quarterly(string $code): self
    {
        if (preg_match('/^(\d{4})Q([1-4])$/', $code, $m) !== 1) {
            throw new \DomainException('A quarterly period is written as YYYYQn, for example 2026Q4.');
        }

        $firstMonth = ((int) $m[2] - 1) * 3 + 1;
        $first      = new \DateTimeImmutable(sprintf('%s-%02d-01', $m[1], $firstMonth));

        return new self(
            Dhis2PeriodType::Quarterly,
            $m[1] . 'Q' . $m[2],
            $first->format('Y-m-d'),
            $first->modify('+2 months')->modify('last day of this month')->format('Y-m-d'),
        );
    }

    private static function weekly(string $code): self
    {
        if (preg_match('/^(\d{4})W(0?[1-9]|[1-4]\d|5[0-3])$/', $code, $m) !== 1) {
            throw new \DomainException('A weekly period is written as YYYYWn, for example 2026W50.');
        }

        $week   = (int) $m[2];
        $monday = (new \DateTimeImmutable('2000-01-01'))->setISODate((int) $m[1], $week, 1)->setTime(0, 0);

        // Week 53 does not exist in every year. setISODate rolls it over into
        // the next year rather than refusing, so a round trip is the check.
        if ($monday->format('o') !== $m[1] || (int) $monday->format('W') !== $week) {
            throw new \DomainException(sprintf('Week %d does not exist in %s.', $week, $m[1]));
        }

        return new self(
            Dhis2PeriodType::Weekly,
            $m[1] . 'W' . $week,
            $monday->format('Y-m-d'),
            $monday->modify('+6 days')->format('Y-m-d'),
        );
    }
}
