<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\ValueObjects;

/**
 * Where a theatre case stands on the list.
 *
 * THE LINE THAT MATTERS IS `InTheatre`. Before it, a case can be cancelled or
 * postponed and nothing has been done to the patient or charged to the bill.
 * From it onward the operation has happened, so the case can no longer be
 * cancelled or voided: it is closed by its operation note instead. That is
 * why the bill is raised at this moment and not when the case is booked — a
 * charge raised at booking has no clean way back if the list changes.
 *
 * `Postponed` and `Cancelled` do not hold the room. A slot given back is a
 * slot somebody else can book, exactly as the diary treats a cancelled
 * appointment.
 */
enum TheatreCaseStatus: string
{
    case Booked     = 'booked';
    case Consented  = 'consented';
    case InTheatre  = 'in_theatre';
    case Recovery   = 'recovery';
    case Completed  = 'completed';
    case Cancelled  = 'cancelled';
    case Postponed  = 'postponed';

    public static function parse(string $value): self
    {
        return self::tryFrom(strtolower(trim($value)))
            ?? throw new \DomainException(sprintf(
                'Unknown theatre status "%s". Expected one of: %s.',
                $value,
                implode(', ', array_column(self::cases(), 'value')),
            ));
    }

    /** Does this case hold its room over the window it is booked for? */
    public function holdsTheatre(): bool
    {
        return match ($this) {
            self::Booked, self::Consented, self::InTheatre, self::Recovery => true,
            default => false,
        };
    }

    /** Has the patient gone past the point of cancelling? */
    public function reachedTheatre(): bool
    {
        return match ($this) {
            self::InTheatre, self::Recovery, self::Completed => true,
            default => false,
        };
    }

    /** Is it over: finished, or taken off the list? */
    public function isFinal(): bool
    {
        return $this === self::Completed || $this === self::Cancelled;
    }

    /**
     * The only moves the list allows. Consent is recorded as a separate act
     * and moves Booked to Consented itself, so it is not in this table.
     */
    public function canMoveTo(self $to): bool
    {
        return \in_array($to, match ($this) {
            self::Booked     => [self::Consented, self::Postponed, self::Cancelled],
            self::Consented  => [self::InTheatre, self::Postponed, self::Cancelled],
            self::Postponed  => [self::Booked, self::Consented, self::Cancelled],
            self::InTheatre  => [self::Recovery, self::Completed],
            self::Recovery   => [self::Completed],
            self::Completed, self::Cancelled => [],
        }, true);
    }

    public function label(): string
    {
        return match ($this) {
            self::Booked    => 'Booked',
            self::Consented => 'Consented',
            self::InTheatre => 'In theatre',
            self::Recovery  => 'In recovery',
            self::Completed => 'Completed',
            self::Cancelled => 'Cancelled',
            self::Postponed => 'Postponed',
        };
    }
}
