<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\ValueObjects;

/** SRS 4.3. IPD is a FLAG in v1 — no beds, no wards, just the type and the dates. */
enum VisitType: string
{
    case WalkIn     = 'walk_in';
    case Outpatient = 'opd';
    case Inpatient  = 'ipd';

    public static function parse(string $value): self
    {
        return self::tryFrom(strtolower(trim($value)))
            ?? throw new \DomainException('Visit type must be one of: walk_in, opd, ipd.');
    }

    public function label(): string
    {
        return match ($this) {
            self::WalkIn     => 'Walk-in',
            self::Outpatient => 'Outpatient',
            self::Inpatient  => 'Inpatient',
        };
    }

    /** 4.3: a walk-in may go straight to the doctor, or straight to the lab. */
    public function maySkipTriage(): bool
    {
        return $this === self::WalkIn;
    }

    /** IPD charges accumulate on one open bill until discharge (4.3). */
    public function billStaysOpen(): bool
    {
        return $this === self::Inpatient;
    }
}
