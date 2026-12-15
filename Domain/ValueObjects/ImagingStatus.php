<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\ValueObjects;

/**
 * The life of one imaging request.
 *
 *   requested -> scheduled -> performed -> reported
 *        \           \
 *         +-----------+--> cancelled        (before performance only)
 *
 * `requested` and `scheduled` are the two PENDING states: work still owed to
 * the radiographer. `scheduled` is `requested` with a date on it, and a
 * request can be performed straight from either.
 */
enum ImagingStatus: string
{
    case Requested = 'requested';
    case Scheduled = 'scheduled';
    case Performed = 'performed';
    case Reported  = 'reported';
    case Cancelled = 'cancelled';

    public static function parse(string $value): self
    {
        return self::tryFrom(strtolower(trim($value)))
            ?? throw new \DomainException(sprintf(
                'Unknown imaging status "%s". Expected one of: %s.',
                $value,
                implode(', ', array_column(self::cases(), 'value')),
            ));
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    public function isPending(): bool
    {
        return $this === self::Requested || $this === self::Scheduled;
    }
}
