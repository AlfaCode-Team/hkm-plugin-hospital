<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\ValueObjects;

/**
 * Where an admission stands.
 *
 * Only `Admitted` occupies a bed. Everything else is an ENDING, and the four
 * endings are kept apart because the hospital answers for them differently: a
 * death is reported, an absconder is chased for the bill, a transfer is
 * somebody else's patient now, and a discharge is the ordinary case.
 * Collapsing them into "not admitted" would make three of those four
 * unreportable.
 */
enum AdmissionStatus: string
{
    case Admitted    = 'admitted';
    case Discharged  = 'discharged';
    case Absconded   = 'absconded';
    case Transferred = 'transferred';
    case Died        = 'died';

    public static function parse(string $value): self
    {
        return self::tryFrom(strtolower(trim($value)))
            ?? throw new \DomainException(sprintf(
                'Unknown admission status "%s". Expected one of: %s.',
                $value,
                implode(', ', array_column(self::cases(), 'value')),
            ));
    }

    /** Is the patient still in a bed? */
    public function isLive(): bool
    {
        return $this === self::Admitted;
    }

    /** Does reaching this status free the bed and stop the clock? */
    public function endsTheStay(): bool
    {
        return $this !== self::Admitted;
    }

    public function label(): string
    {
        return match ($this) {
            self::Admitted    => 'On the ward',
            self::Discharged  => 'Discharged',
            self::Absconded   => 'Absconded',
            self::Transferred => 'Transferred out',
            self::Died        => 'Died',
        };
    }
}
