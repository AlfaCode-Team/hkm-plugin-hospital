<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\ValueObjects;

/**
 * What a unit of blood IS once it has been processed. The component decides
 * its shelf life and which compatibility rules apply to it.
 *
 * SHELF LIFE IS PER COMPONENT, which is why a unit's expiry is stored on the
 * unit at receipt rather than derived at read time. A derived expiry would
 * change if a constant here were edited, and the bag already in the fridge
 * would silently change its date with it.
 */
enum BloodComponent: string
{
    case WholeBlood      = 'whole_blood';
    case PackedCells     = 'packed_cells';
    case Plasma          = 'plasma';
    case Platelets       = 'platelets';
    case Cryoprecipitate = 'cryoprecipitate';

    public static function parse(string $value): self
    {
        return self::tryFrom(strtolower(trim($value)))
            ?? throw new \DomainException(sprintf(
                'Unknown component "%s". Expected one of: %s.',
                $value,
                implode(', ', self::values()),
            ));
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    public function label(): string
    {
        return match ($this) {
            self::WholeBlood      => 'Whole blood',
            self::PackedCells     => 'Packed red cells',
            self::Plasma          => 'Plasma',
            self::Platelets       => 'Platelets',
            self::Cryoprecipitate => 'Cryoprecipitate',
        };
    }

    /**
     * Days from collection to expiry, as the component is stored.
     *
     * Whole blood and packed cells in CPDA-1 bags: 35 days. Platelets are the
     * short one, five days at room temperature. Plasma and cryoprecipitate are
     * frozen and keep a year.
     *
     * These are the figures this system is built to. A branch that uses a bag
     * with a different licence must change them here, and the change applies
     * to units received after it, never to units already on the shelf.
     */
    public function shelfLifeDays(): int
    {
        return match ($this) {
            self::WholeBlood, self::PackedCells => 35,
            self::Platelets                     => 5,
            self::Plasma, self::Cryoprecipitate => 365,
        };
    }

    /** Red cells carry the Rh (D) antigen that matters for an Rh-negative patient. */
    public function carriesRedCells(): bool
    {
        return $this === self::WholeBlood || $this === self::PackedCells;
    }
}
