<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\ValueObjects;

/**
 * One scheduled dose, on the medication administration record.
 *
 * `Missed` and `Refused` are separate on purpose and the difference is
 * clinical: a missed dose is the ward's failure, a refused one is the
 * patient's decision. A chart that records both as "not given" cannot tell a
 * doctor which of the two happened, and the two call for opposite responses.
 */
enum MedicationStatus: string
{
    case Due      = 'due';
    case Given    = 'given';
    case Missed   = 'missed';
    case Refused  = 'refused';
    case Held     = 'held';      // deliberately withheld, on an instruction

    public static function parse(string $value): self
    {
        return self::tryFrom(strtolower(trim($value)))
            ?? throw new \DomainException(sprintf(
                'Unknown medication status "%s". Expected one of: %s.',
                $value,
                implode(', ', array_column(self::cases(), 'value')),
            ));
    }

    public function isOutstanding(): bool
    {
        return $this === self::Due;
    }

    /** Did the medicine actually leave the trolley? Only this one consumes stock. */
    public function consumesStock(): bool
    {
        return $this === self::Given;
    }

    public function label(): string
    {
        return match ($this) {
            self::Due     => 'Due',
            self::Given   => 'Given',
            self::Missed  => 'Missed',
            self::Refused => 'Refused by patient',
            self::Held    => 'Held on instruction',
        };
    }
}
