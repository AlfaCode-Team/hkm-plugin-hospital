<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\ValueObjects;

/** SRS 3.3: "Day 08:00 to 20:00 and Night 20:00 to 08:00 (editable in settings)." */
enum ShiftType: string
{
    case Day   = 'day';
    case Night = 'night';

    public static function parse(string $value): self
    {
        return self::tryFrom(strtolower(trim($value)))
            ?? throw new \DomainException('Shift type must be day or night.');
    }

    /**
     * The night shift is the one that crosses midnight, and 3.3 says it is
     * still ONE shift carrying ONE date: the date it started. Every report that
     * groups by day depends on this, which is why it is stated on the type
     * rather than rediscovered in each query.
     */
    public function crossesMidnight(): bool
    {
        return $this === self::Night;
    }
}
