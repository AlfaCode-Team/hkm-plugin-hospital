<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\ValueObjects;

/**
 * One transfusion-transmissible infection screen on one donation: whether the
 * test was run, and if so what it showed. Three states, because "tested and
 * negative" and "not tested" look identical on a column that holds only a
 * boolean, and a unit released on the second is the dangerous mistake.
 */
enum ScreenResult: string
{
    case NotTested   = 'not_tested';
    case NonReactive = 'non_reactive';
    case Reactive    = 'reactive';

    public static function parse(string $value): self
    {
        return self::tryFrom(strtolower(trim($value)))
            ?? throw new \DomainException(sprintf(
                'Unknown screen result "%s". Expected one of: %s.',
                $value,
                implode(', ', array_column(self::cases(), 'value')),
            ));
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    public function isComplete(): bool
    {
        return $this === self::NonReactive;
    }
}
