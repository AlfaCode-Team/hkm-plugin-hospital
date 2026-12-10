<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\ValueObjects;

/**
 * A transfer between stores, in four steps.
 *
 * Two of them exist for one reason: the main store DISPATCHES twenty boxes and
 * the ward ACKNOWLEDGES eighteen. Collapsing dispatch and receipt into one
 * "transfer" makes the missing two invisible until a stock take months later,
 * at which point they are the ward's problem and nobody can say why.
 */
enum TransferStatus: string
{
    case Ordered      = 'ordered';
    case Approved     = 'approved';
    case Dispatched   = 'dispatched';
    case Acknowledged = 'acknowledged';
    case Cancelled    = 'cancelled';

    public static function parse(string $value): self
    {
        return self::tryFrom(strtolower(trim($value)))
            ?? throw new \DomainException(sprintf(
                'Unknown transfer status "%s". Expected one of: %s.',
                $value,
                implode(', ', array_column(self::cases(), 'value')),
            ));
    }

    /** Has the stock actually left the sending store? */
    public function stockHasMoved(): bool
    {
        return $this === self::Dispatched || $this === self::Acknowledged;
    }

    public function isFinished(): bool
    {
        return $this === self::Acknowledged || $this === self::Cancelled;
    }

    /** May it still be called off? Not once the boxes are on a trolley. */
    public function isCancellable(): bool
    {
        return $this === self::Ordered || $this === self::Approved;
    }

    public function label(): string
    {
        return match ($this) {
            self::Ordered      => 'Requested',
            self::Approved     => 'Approved, not yet sent',
            self::Dispatched   => 'Sent, not yet confirmed',
            self::Acknowledged => 'Received',
            self::Cancelled    => 'Cancelled',
        };
    }
}
