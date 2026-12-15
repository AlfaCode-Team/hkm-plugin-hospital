<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\ValueObjects;

/** SRS 3.1. One person may hold several of these (3.1, last line). */
enum Role: string
{
    case Owner    = 'owner';
    case Admin    = 'admin';
    case Cashier  = 'cashier';
    case Triage   = 'triage';
    case Nurse    = 'nurse';
    case Doctor   = 'doctor';
    case Lab      = 'lab';
    case Pharmacy = 'pharmacy';

    // ── Added with the departments of 2026-12 ────────────────────────────
    // Each of these exists because a module was added that somebody has to
    // RUN, and handing that job to an existing role was wrong in a way that
    // matters: a lab technician is not a radiographer, and giving the lab
    // row 'A' on imaging would have let anyone who reads blood results
    // report a chest X-ray. A new department gets a new role, and the
    // matrix below grants it the minimum that lets it work.
    case Radiographer = 'radiographer';
    case Midwife      = 'midwife';
    case Theatre      = 'theatre';
    case BloodBank    = 'bloodbank';
    case Records      = 'records';

    public static function parse(string $value): self
    {
        return self::tryFrom(strtolower(trim($value)))
            ?? throw new \DomainException(sprintf(
                'Unknown role "%s". Expected one of: %s.',
                $value,
                implode(', ', array_column(self::cases(), 'value')),
            ));
    }

    /** Only the owner crosses branches (3.1, 5.11 FR-11.3). */
    public function seesEveryBranch(): bool
    {
        return $this === self::Owner;
    }

    /** Who may approve a void (FR-8.5) or unlock a user (3.4). */
    public function isAdministrative(): bool
    {
        return $this === self::Owner || $this === self::Admin;
    }

    public function label(): string
    {
        return match ($this) {
            self::Owner    => 'Owner / Super Admin',
            self::Admin    => 'Branch Admin',
            self::Cashier  => 'Receptionist / Cashier',
            self::Triage   => 'Triage Nurse',
            self::Nurse    => 'Nurse',
            self::Doctor   => 'Doctor',
            self::Lab      => 'Lab Technician',
            self::Pharmacy => 'Pharmacy Attendant',
            self::Radiographer => 'Radiographer',
            self::Midwife      => 'Midwife',
            self::Theatre      => 'Theatre / Operating Room',
            self::BloodBank    => 'Blood Bank Technician',
            self::Records      => 'Health Records Officer',
        };
    }
}
