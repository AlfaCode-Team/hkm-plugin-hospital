<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\ValueObjects;

/**
 * How soon a study is wanted. The worklist sorts on {@see rank()}, so the
 * stat study is always at the top of the radiographer's screen, whatever
 * order it was requested in.
 */
enum ImagingUrgency: string
{
    case Routine = 'routine';
    case Urgent  = 'urgent';
    case Stat    = 'stat';

    public static function parse(string $value): self
    {
        return self::tryFrom(strtolower(trim($value)))
            ?? throw new \DomainException(sprintf(
                'Unknown urgency "%s". Expected one of: %s.',
                $value,
                implode(', ', self::values()),
            ));
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /** Lower sorts first. Mirrored in the worklist's SQL CASE. */
    public function rank(): int
    {
        return match ($this) {
            self::Stat    => 0,
            self::Urgent  => 1,
            self::Routine => 2,
        };
    }
}
