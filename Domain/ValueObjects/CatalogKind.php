<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\ValueObjects;

/**
 * The four catalogs of SRS 5.6, which the system ships EMPTY: "The Branch Admin
 * enters all catalogs through simple screens, with CSV import for large lists."
 *
 * Each maps to its own table, because their columns genuinely differ — a
 * medicine has a buying price and a reorder level, a lab test has result fields.
 * The enum exists so one set of routes, one import path and one price-history
 * table serve all four instead of four near-identical copies.
 */
enum CatalogKind: string
{
    case Medicine  = 'medicines';
    case LabTest   = 'lab-tests';
    case Procedure = 'procedures';
    case Service   = 'services';

    public static function parse(string $value): self
    {
        return self::tryFrom(strtolower(trim($value)))
            ?? throw new \DomainException(sprintf(
                'Unknown catalog "%s". Expected one of: %s.',
                $value,
                implode(', ', array_column(self::cases(), 'value')),
            ));
    }

    /** The table it lives in. Used to build SQL, so it is never request data. */
    public function table(): string
    {
        return match ($this) {
            self::Medicine  => 'hms_medicines',
            self::LabTest   => 'hms_lab_tests',
            self::Procedure => 'hms_procedures',
            self::Service   => 'hms_services',
        };
    }

    /** The chargeable kind a line of this catalog becomes on a bill. */
    public function billItemType(): BillItemType
    {
        return match ($this) {
            self::Medicine  => BillItemType::Medicine,
            self::LabTest   => BillItemType::LabTest,
            self::Procedure => BillItemType::Procedure,
            self::Service   => BillItemType::Service,
        };
    }

    /** The column holding the price a patient is charged. */
    public function priceColumn(): string
    {
        return $this === self::Medicine ? 'sell_price' : 'price';
    }
}
