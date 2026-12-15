<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\ValueObjects;

/**
 * Which DHIS2 age band an outpatient falls in, on the day they attended.
 *
 * The age is taken on the VISIT date, not today: a child who turned five last
 * week and came in before that birthday is in the under-5 band. A date of birth
 * is preferred; the age recorded at registration is the fallback, and is
 * honest about being a fallback because it is only as good as the day it was
 * typed. Nothing recorded at all is the band `unknown`, so the total still adds
 * up to the attendances.
 */
final class Dhis2AgeBand
{
    public static function of(?string $dob, ?int $ageYears, string $onDay): string
    {
        $years = self::yearsOn($dob, $onDay) ?? $ageYears;

        return match (true) {
            $years === null || $years < 0 => 'unknown',
            $years < 5                    => 'under_5',
            $years < 15                   => '5_14',
            $years < 50                   => '15_49',
            default                       => '50_plus',
        };
    }

    private static function yearsOn(?string $dob, string $onDay): ?int
    {
        if ($dob === null || trim($dob) === '') {
            return null;
        }

        $born = \DateTimeImmutable::createFromFormat('!Y-m-d', substr($dob, 0, 10));
        $day  = \DateTimeImmutable::createFromFormat('!Y-m-d', substr($onDay, 0, 10));

        if ($born === false || $day === false || $born > $day) {
            return null;
        }

        return (int) $born->diff($day)->format('%y');
    }
}
