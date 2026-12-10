<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\ValueObjects;

/** A request to the payer, before the work is done. */
enum PreauthStatus: string
{
    case Pending  = 'pending';
    case Approved = 'approved';
    case Declined = 'declined';
    case Expired  = 'expired';

    public static function parse(string $value): self
    {
        return self::tryFrom(strtolower(trim($value)))
            ?? throw new \DomainException(sprintf(
                'Unknown pre-authorisation status "%s". Expected one of: %s.',
                $value,
                implode(', ', array_column(self::cases(), 'value')),
            ));
    }

    /**
     * May work covered by this authorisation go ahead?
     *
     * An EXPIRED authorisation may not, even though it was once approved —
     * which is why expiry is a status rather than a date somebody is expected
     * to notice.
     */
    public function permitsWork(): bool
    {
        return $this === self::Approved;
    }

    public function label(): string
    {
        return match ($this) {
            self::Pending  => 'Waiting for the payer',
            self::Approved => 'Approved',
            self::Declined => 'Declined',
            self::Expired  => 'Expired',
        };
    }
}
