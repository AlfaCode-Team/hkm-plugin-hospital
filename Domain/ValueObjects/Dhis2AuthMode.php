<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\ValueObjects;

/** How this branch proves itself to its DHIS2 instance. */
enum Dhis2AuthMode: string
{
    /** A Personal Access Token, sent as `Authorization: ApiToken …`. */
    case Token = 'token';
    /** A username and password, sent as HTTP Basic. */
    case Basic = 'basic';

    public static function parse(string $raw): self
    {
        return self::tryFrom(strtolower(trim($raw)))
            ?? throw new \DomainException('Choose token or basic.');
    }
}
