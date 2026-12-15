<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\ValueObjects;

/**
 * Where a pregnancy episode stands.
 *
 * `delivered` is set by recording a delivery, never picked by hand: a register
 * that said "delivered" with no delivery behind it would be a fact nobody could
 * be asked about. `terminated` and `lost_to_followup` are the two ways an
 * episode closes without a birth, and both are closed by hand, with a note.
 */
enum PregnancyStatus: string
{
    case Active         = 'active';
    case Delivered      = 'delivered';
    case Terminated     = 'terminated';
    case LostToFollowup = 'lost_to_followup';

    public static function parse(string $value): self
    {
        return self::tryFrom(strtolower(trim($value)))
            ?? throw new \DomainException(sprintf('Unknown pregnancy status "%s".', $value));
    }

    /** Only an open episode takes contacts, a delivery or an edit. */
    public function isOpen(): bool
    {
        return $this === self::Active;
    }

    /** The outcomes a person may pick by hand when closing an episode. */
    public static function closable(): array
    {
        return [self::Terminated, self::LostToFollowup];
    }
}
