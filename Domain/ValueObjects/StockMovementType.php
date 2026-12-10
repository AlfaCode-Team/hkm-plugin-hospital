<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\ValueObjects;

/**
 * SRS 6.2 `stock_movement.type`, and the reason stock is never a stored number.
 *
 * "Stock on hand for a medicine is calculated from stock_movement. Do not store
 * a separately editable quantity." (6.2, closing line.) A stored quantity and a
 * movement log disagree the first time one write succeeds and the other does
 * not — and then there is no way to tell which one lied.
 *
 * SYNC-8 needs the same thing for a different reason: movements sync as EVENTS,
 * so two branches' days add up instead of overwriting each other.
 */
enum StockMovementType: string
{
    case Opening = 'opening';   // FR-7.1, counted in at go-live
    case Receive = 'receive';   // FR-7.1, a delivery
    case Sale    = 'sale';      // FR-7.2, POS or dispensing — reduces
    case Adjust  = 'adjust';    // FR-7.5, damage/loss/correction — signed, reason required
    case Void    = 'void';      // FR-8.5, a voided sale puts it back

    public static function parse(string $value): self
    {
        return self::tryFrom(strtolower(trim($value)))
            ?? throw new \DomainException(sprintf(
                'Unknown stock movement type "%s". Expected one of: %s.',
                $value,
                implode(', ', array_column(self::cases(), 'value')),
            ));
    }

    /**
     * Which way this type moves the shelf.
     *
     * `Adjust` is the exception and returns 0: its quantity is SIGNED, because
     * a correction goes both ways. Forcing it to one direction would mean a
     * second "adjust_up" type, and then a stock-take that nets to zero becomes
     * two rows that each have to be got right.
     */
    public function direction(): int
    {
        return match ($this) {
            self::Opening, self::Receive, self::Void => 1,
            self::Sale                               => -1,
            self::Adjust                             => 0,
        };
    }

    /** FR-7.5: an adjustment without a reason is not recordable. */
    public function requiresReason(): bool
    {
        return $this === self::Adjust || $this === self::Void;
    }
}
