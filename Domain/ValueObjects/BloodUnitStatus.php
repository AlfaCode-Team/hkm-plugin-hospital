<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\ValueObjects;

/**
 * Where a unit of blood is in its life. A unit moves along these edges and no
 * others; {@see allows()} is the whole rule, and the service asks it before
 * every status write:
 *
 *   quarantine → available   (released, on a complete non-reactive screen)
 *   quarantine → discarded   (reactive screen, or a discard with a reason)
 *   available  → quarantine  (pulled back for a check)
 *   available  → reserved    (crossmatched compatible for one patient)
 *   reserved   → available   (crossmatch voided, or request cancelled)
 *   reserved   → issued      (leaves the fridge for a named patient)
 *   issued     → transfused  (completed at the bedside)
 *   issued     → available  (returned unused, the transfusion voided)
 *   any shelf  → expired    (its date has passed; swept, never silently)
 *   expired    → discarded
 *
 * `transfused` and `discarded` are terminal. A discarded unit is kept, not
 * deleted: the hospital must be able to say where every bag went.
 */
enum BloodUnitStatus: string
{
    case Quarantine = 'quarantine';
    case Available  = 'available';
    case Reserved   = 'reserved';
    case Issued     = 'issued';
    case Transfused = 'transfused';
    case Expired    = 'expired';
    case Discarded  = 'discarded';

    public static function parse(string $value): self
    {
        return self::tryFrom(strtolower(trim($value)))
            ?? throw new \DomainException(sprintf(
                'Unknown unit status "%s". Expected one of: %s.',
                $value,
                implode(', ', self::values()),
            ));
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    public function allows(self $to): bool
    {
        return \in_array($to, match ($this) {
            self::Quarantine => [self::Available, self::Discarded, self::Expired],
            self::Available  => [self::Quarantine, self::Reserved, self::Discarded, self::Expired],
            self::Reserved   => [self::Available, self::Issued, self::Discarded, self::Expired],
            self::Issued     => [self::Transfused, self::Available, self::Discarded],
            self::Expired    => [self::Discarded],
            self::Transfused, self::Discarded => [],
        }, true);
    }

    /** A unit that can still be given to a patient, in principle. */
    public function isUsable(): bool
    {
        return $this === self::Available || $this === self::Reserved;
    }

    /** Still physically in the fridge and not yet spoken for by a patient. */
    public function isOnShelf(): bool
    {
        return match ($this) {
            self::Quarantine, self::Available, self::Reserved => true,
            default => false,
        };
    }
}
