<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\ValueObjects;

/**
 * The state of the BED, which is not the same question as whether somebody is
 * in it.
 *
 * Occupancy is an open row in `hms_bed_assignments`. This enum is what the bed
 * itself is fit for: a bed can be empty and still unusable, and a ward board
 * that cannot say so sends a patient to a broken bed at two in the morning.
 */
enum BedStatus: string
{
    case Available   = 'available';
    case Cleaning    = 'cleaning';
    case Maintenance = 'maintenance';
    case Reserved    = 'reserved';

    public static function parse(string $value): self
    {
        return self::tryFrom(strtolower(trim($value)))
            ?? throw new \DomainException(sprintf(
                'Unknown bed status "%s". Expected one of: %s.',
                $value,
                implode(', ', array_column(self::cases(), 'value')),
            ));
    }

    /**
     * May a patient be put here, assuming nobody is in it?
     *
     * A RESERVED bed may: reserving is how a ward holds a bed for a patient
     * who is on their way, and the admission that follows is the thing the
     * reservation was for. Refusing it would mean a ward could reserve a bed
     * and then be unable to use it.
     */
    public function admitsPatients(): bool
    {
        return $this === self::Available || $this === self::Reserved;
    }

    public function label(): string
    {
        return match ($this) {
            self::Available   => 'Available',
            self::Cleaning    => 'Being cleaned',
            self::Maintenance => 'Out of service',
            self::Reserved    => 'Reserved',
        };
    }
}
