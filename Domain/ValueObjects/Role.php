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
        };
    }
}
