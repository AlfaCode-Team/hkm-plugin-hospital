<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\ValueObjects;

/** FR-10.1: "supplies, utilities, salaries, transport, other". */
enum ExpenseCategory: string
{
    case Supplies  = 'supplies';
    case Utilities = 'utilities';
    case Salaries  = 'salaries';
    case Transport = 'transport';
    case Other     = 'other';

    public static function parse(string $value): self
    {
        return self::tryFrom(strtolower(trim($value)))
            ?? throw new \DomainException(sprintf(
                'Unknown expense category "%s". Expected one of: %s.',
                $value,
                implode(', ', array_column(self::cases(), 'value')),
            ));
    }
}
