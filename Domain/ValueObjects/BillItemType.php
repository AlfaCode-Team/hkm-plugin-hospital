<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\ValueObjects;

/**
 * The four things a bill can charge for (FR-9.1), which are also the four
 * categories the daily sales summary splits cash by (8.2).
 *
 * The two lists being the same list is not a coincidence and must stay true: a
 * fifth chargeable kind added here without a column in that report is revenue
 * that silently stops being counted anywhere.
 */
enum BillItemType: string
{
    case Service   = 'service';     // consultation, registration, admission (FR-6.4)
    case LabTest   = 'lab_test';
    case Procedure = 'procedure';
    case Medicine  = 'medicine';

    public static function parse(string $value): self
    {
        return self::tryFrom(strtolower(trim($value)))
            ?? throw new \DomainException(sprintf(
                'Unknown bill item type "%s". Expected one of: %s.',
                $value,
                implode(', ', array_column(self::cases(), 'value')),
            ));
    }

    public function label(): string
    {
        return match ($this) {
            self::Service   => 'Consultation and fees',
            self::LabTest   => 'Laboratory',
            self::Procedure => 'Procedures',
            self::Medicine  => 'Medicine',
        };
    }
}
