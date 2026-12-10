<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\ValueObjects;

/** FR-4.3: "numeric (with unit and normal range), text, or positive/negative". */
enum LabResultType: string
{
    case Numeric  = 'numeric';
    case Text     = 'text';
    case Boolean  = 'boolean';   // positive / negative

    public static function parse(string $value): self
    {
        return self::tryFrom(strtolower(trim($value)))
            ?? throw new \DomainException('Result type must be numeric, text or boolean.');
    }

    /** Only a numeric field has a range to fall outside of (FR-4.4). */
    public function hasRange(): bool
    {
        return $this === self::Numeric;
    }
}
