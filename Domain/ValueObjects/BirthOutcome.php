<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\ValueObjects;

/**
 * What became of one baby at birth, in the four categories the perinatal
 * return uses.
 *
 * The line that matters is {@see bornAlive()}. A live birth and a neonatal
 * death both breathed at birth, so both carry an Apgar score; a stillbirth
 * never did, and an Apgar recorded against one is a typing error to refuse.
 */
enum BirthOutcome: string
{
    case LiveBirth           = 'live_birth';
    case FreshStillbirth     = 'fresh_stillbirth';
    case MaceratedStillbirth = 'macerated_stillbirth';
    case NeonatalDeath       = 'neonatal_death';

    public static function parse(string $value): self
    {
        return self::tryFrom(strtolower(trim($value)))
            ?? throw new \DomainException(sprintf('Unknown birth outcome "%s".', $value));
    }

    public function bornAlive(): bool
    {
        return $this === self::LiveBirth || $this === self::NeonatalDeath;
    }
}
