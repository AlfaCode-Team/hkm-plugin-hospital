<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\ValueObjects;

/** An order to a supplier. */
enum PurchaseOrderStatus: string
{
    case Draft        = 'draft';
    case Submitted    = 'submitted';
    case Approved     = 'approved';
    case PartReceived = 'part_received';
    case Received     = 'received';
    case Cancelled    = 'cancelled';

    public static function parse(string $value): self
    {
        return self::tryFrom(strtolower(trim($value)))
            ?? throw new \DomainException(sprintf(
                'Unknown purchase order status "%s". Expected one of: %s.',
                $value,
                implode(', ', array_column(self::cases(), 'value')),
            ));
    }

    /**
     * May a delivery be booked against it?
     *
     * Only once it is APPROVED. Receiving against a draft would let anybody
     * bring stock in — and a cost price with it — without the order ever
     * having been agreed by somebody who may spend money.
     */
    public function acceptsDeliveries(): bool
    {
        return $this === self::Approved || $this === self::PartReceived;
    }

    public function isEditable(): bool
    {
        return $this === self::Draft;
    }

    public function isCancellable(): bool
    {
        return $this !== self::Received && $this !== self::Cancelled;
    }

    public function label(): string
    {
        return match ($this) {
            self::Draft        => 'Draft',
            self::Submitted    => 'Awaiting approval',
            self::Approved     => 'Approved',
            self::PartReceived => 'Part delivered',
            self::Received     => 'Delivered',
            self::Cancelled    => 'Cancelled',
        };
    }
}
