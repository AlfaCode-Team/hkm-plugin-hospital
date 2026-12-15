<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\ValueObjects;

/**
 * How the baby (or babies) came out. The DHIS2 return counts deliveries by
 * exactly these four, so the list is closed: a fifth word would be a row the
 * national report silently drops.
 */
enum DeliveryMode: string
{
    case Svd              = 'svd';
    case AssistedVaginal  = 'assisted_vaginal';
    case Caesarean        = 'caesarean';
    case Breech           = 'breech';

    public static function parse(string $value): self
    {
        return self::tryFrom(strtolower(trim($value)))
            ?? throw new \DomainException(sprintf('Unknown delivery mode "%s".', $value));
    }

    public function label(): string
    {
        return match ($this) {
            self::Svd             => 'Spontaneous vaginal',
            self::AssistedVaginal => 'Assisted vaginal',
            self::Caesarean       => 'Caesarean section',
            self::Breech          => 'Breech',
        };
    }
}
