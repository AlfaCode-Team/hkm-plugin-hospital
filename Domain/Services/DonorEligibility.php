<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\Services;

/**
 * Whether a donor may give blood today, and if not, why and from when.
 *
 * Eligibility is an ANSWER computed from the donor's facts, never a stored
 * flag. A stored "eligible" column goes stale the morning after a donor gave
 * blood, and nothing re-sets it when the interval runs out.
 *
 * A deferral ends ON its date: "deferred until 20 Dec" means the donor may
 * give on 20 Dec. The interval runs the same way: last gift plus the interval
 * is the first eligible day.
 *
 * Pure. No clock and no database: the date is passed in, so the boundary can
 * be tested on the exact day it opens.
 *
 * THE MINIMUM INTERVAL BETWEEN WHOLE-BLOOD DONATIONS is a constant per sex
 * here. The figures are the ones this system is built to; the national blood
 * service's SOP governs and a branch that differs changes them here and
 * nowhere else.
 */
final class DonorEligibility
{
    public const int MIN_AGE = 18;
    public const int MAX_AGE = 65;

    public const int INTERVAL_MALE_DAYS   = 56;
    public const int INTERVAL_FEMALE_DAYS = 84;

    /**
     * @return array{eligible: bool, reasons: list<string>, eligibleOn: ?string}
     *         eligibleOn is the first day the donor may give again on the
     *         interval and deferral grounds, or null when it depends on
     *         something no date can settle (an inactive record, an age).
     */
    public static function assess(
        bool $isActive,
        string $sex,
        string $dateOfBirth,
        bool $isDeferred,
        ?string $deferredUntil,
        ?string $lastDonatedOn,
        string $today,
    ): array {
        $reasons = [];

        if (!$isActive) {
            return ['eligible' => false, 'reasons' => ['This donor record is deactivated.'], 'eligibleOn' => null];
        }

        $age = self::ageOn($dateOfBirth, $today);

        if ($age < self::MIN_AGE || $age > self::MAX_AGE) {
            $reasons[] = sprintf('Aged %d. Donors are accepted from %d to %d.', $age, self::MIN_AGE, self::MAX_AGE);
        }

        $openOn = self::openingDate($isDeferred, $deferredUntil, $lastDonatedOn, $sex, $today);

        if ($openOn !== null && $openOn > $today) {
            if ($isDeferred && $deferredUntil !== null && $deferredUntil > $today) {
                $reasons[] = sprintf('Deferred until %s.', $deferredUntil);
            }

            if ($lastDonatedOn !== null) {
                $reasons[] = sprintf(
                    'Last gave on %s. The minimum interval is %d days, so the next day is %s.',
                    $lastDonatedOn,
                    self::intervalFor($sex),
                    self::addDays($lastDonatedOn, self::intervalFor($sex)),
                );
            }
        } elseif ($isDeferred && $deferredUntil === null) {
            // Deferred with no end date: permanent until someone reinstates.
            $reasons[] = 'Deferred with no end date. A reinstatement is needed.';
            $openOn = null;
        }

        return [
            'eligible'   => $reasons === [],
            'reasons'    => $reasons,
            'eligibleOn' => $reasons === [] ? null : $openOn,
        ];
    }

    /** The minimum days between two whole-blood donations for this sex. */
    public static function intervalFor(string $sex): int
    {
        return strtolower($sex) === 'female' ? self::INTERVAL_FEMALE_DAYS : self::INTERVAL_MALE_DAYS;
    }

    /** Whole years between a date of birth and a day. */
    public static function ageOn(string $dateOfBirth, string $today): int
    {
        $birth = new \DateTimeImmutable(substr($dateOfBirth, 0, 10));
        $now   = new \DateTimeImmutable(substr($today, 0, 10));

        return (int) $birth->diff($now)->format('%y');
    }

    /**
     * The later of: the deferral end, and the interval end. Null when neither
     * constrains the donor, or when a deferral has no end.
     */
    private static function openingDate(
        bool $isDeferred,
        ?string $deferredUntil,
        ?string $lastDonatedOn,
        string $sex,
        string $today,
    ): ?string {
        $candidates = [];

        if ($isDeferred && $deferredUntil !== null && $deferredUntil > $today) {
            $candidates[] = substr($deferredUntil, 0, 10);
        }

        if ($lastDonatedOn !== null && $lastDonatedOn !== '') {
            $candidates[] = self::addDays($lastDonatedOn, self::intervalFor($sex));
        }

        if ($candidates === []) {
            return null;
        }

        return max($candidates);
    }

    private static function addDays(string $date, int $days): string
    {
        return (new \DateTimeImmutable(substr($date, 0, 10)))->modify(sprintf('+%d days', $days))->format('Y-m-d');
    }
}
