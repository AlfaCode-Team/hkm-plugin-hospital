<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\ValueObjects;

/**
 * Where a booking stands.
 *
 * `NoShow` is the reason this enum is worth having. A cancelled appointment is
 * a slot the clinic got back; a no-show is a slot it lost and a patient who
 * needs chasing. A system that records both as "didn't happen" can tell you
 * neither how busy the clinic really was nor who to ring.
 */
enum AppointmentStatus: string
{
    case Booked    = 'booked';
    case Confirmed = 'confirmed';
    case Arrived   = 'arrived';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
    case NoShow    = 'no_show';

    public static function parse(string $value): self
    {
        return self::tryFrom(strtolower(trim($value)))
            ?? throw new \DomainException(sprintf(
                'Unknown appointment status "%s". Expected one of: %s.',
                $value,
                implode(', ', array_column(self::cases(), 'value')),
            ));
    }

    /** Does this booking still hold a slot in the diary? */
    public function holdsASlot(): bool
    {
        return $this === self::Booked || $this === self::Confirmed || $this === self::Arrived;
    }

    /** Is it over, one way or another? */
    public function isClosed(): bool
    {
        return !$this->holdsASlot();
    }

    /** May the clinic still move or cancel it? */
    public function isChangeable(): bool
    {
        return $this === self::Booked || $this === self::Confirmed;
    }

    public function label(): string
    {
        return match ($this) {
            self::Booked    => 'Booked',
            self::Confirmed => 'Confirmed',
            self::Arrived   => 'Arrived',
            self::Completed => 'Seen',
            self::Cancelled => 'Cancelled',
            self::NoShow    => 'Did not attend',
        };
    }
}
