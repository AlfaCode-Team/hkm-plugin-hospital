<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\ValueObjects;

/**
 * What kind of organisation is paying.
 *
 * There is no `cash` case, deliberately. Cash is the ABSENCE of a payer — a
 * bill with `payer_id` null — and a row standing for it would be a second way
 * to say the same thing, which something would eventually read in only one of
 * the two places.
 */
enum PayerType: string
{
    case Company   = 'company';      // an employer, billed monthly
    case Insurance = 'insurance';    // a scheme, with claims and pre-auth
    case Community = 'community';    // a SACCO or village fund
    case Ngo       = 'ngo';

    public static function parse(string $value): self
    {
        return self::tryFrom(strtolower(trim($value)))
            ?? throw new \DomainException(sprintf(
                'Unknown payer type "%s". Expected one of: %s.',
                $value,
                implode(', ', array_column(self::cases(), 'value')),
            ));
    }

    public function label(): string
    {
        return match ($this) {
            self::Company   => 'Company',
            self::Insurance => 'Insurance scheme',
            self::Community => 'Community fund',
            self::Ngo       => 'NGO',
        };
    }
}
