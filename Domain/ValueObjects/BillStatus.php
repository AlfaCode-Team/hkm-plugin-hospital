<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\ValueObjects;

/** FR-9.6: "A bill with zero balance shows as Cleared." */
enum BillStatus: string
{
    case Open    = 'open';      // nothing paid yet
    case Partial = 'partial';   // part paid — the remainder is a debt (FR-9.2)
    case Cleared = 'cleared';   // balance zero
    case Voided  = 'voided';    // reversed with a reason (FR-9.8)

    public static function parse(string $value): self
    {
        return self::tryFrom(strtolower(trim($value)))
            ?? throw new \DomainException('Unknown bill status.');
    }

    /** A debt is an unpaid balance on a bill that is not voided (FR-9.5). */
    public function isDebt(): bool
    {
        return $this === self::Open || $this === self::Partial;
    }
}
