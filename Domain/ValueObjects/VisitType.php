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

    /**
     * Must a consultation be chosen before this visit can be opened?
     *
     * TRUE FOR OUTPATIENTS ONLY, and the other two are exemptions this
     * codebase already states in its own words rather than omissions:
     *
     * - A WALK-IN "may go straight to the doctor, OR STRAIGHT TO THE LAB" —
     *   see {@see maySkipTriage()} above. A lab-only walk-in and a dressing
     *   change have no consultation to charge, and demanding one would mean
     *   inventing a fee the patient does not owe.
     * - An INPATIENT is charged an ADMISSION fee, which is deliberately not on
     *   the consultation price list — {@see VisitService::open()} refuses an
     *   admission fee passed as a consultation for exactly that reason.
     *
     * An outpatient is the visit a doctor is seen at by appointment, and one
     * opened with no consultation was the reported fault: it saved, queued the
     * patient, and left nothing to pay at the door, so the fee gate had nothing
     * to hold and the patient reached the doctor without paying.
     */
    public function needsConsultation(): bool
    {
        return $this === self::Outpatient;
    }

    /** IPD charges accumulate on one open bill until discharge (4.3). */
    public function billStaysOpen(): bool
    {
        return $this === self::Inpatient;
    }
}
