<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\ValueObjects;

/**
 * Where a claim stands with the payer.
 *
 * `PartiallyApproved` is its own case and not an approval with a smaller
 * number, because the two call for different work: an approval is filed, a
 * partial approval means somebody must decide who pays the shortfall, and a
 * claims desk that cannot list them separately will not chase them.
 */
enum ClaimStatus: string
{
    case Draft              = 'draft';
    case Submitted          = 'submitted';
    case Approved           = 'approved';
    case PartiallyApproved  = 'partially_approved';
    case Rejected           = 'rejected';
    case Paid               = 'paid';

    public static function parse(string $value): self
    {
        return self::tryFrom(strtolower(trim($value)))
            ?? throw new \DomainException(sprintf(
                'Unknown claim status "%s". Expected one of: %s.',
                $value,
                implode(', ', array_column(self::cases(), 'value')),
            ));
    }

    /** May the hospital still change it? Once it is with the payer, no. */
    public function isEditable(): bool
    {
        return $this === self::Draft;
    }

    /** Is the hospital still waiting to hear? */
    public function isOutstanding(): bool
    {
        return $this === self::Draft || $this === self::Submitted;
    }

    /**
     * Does the payer owe money on this claim?
     *
     * A rejected claim does not, and that is the case that matters: the
     * payment it wrote onto the patient's bill must come back off, which is
     * what returns the balance to the patient.
     */
    public function payerOwes(): bool
    {
        return $this === self::Approved
            || $this === self::PartiallyApproved
            || $this === self::Submitted
            || $this === self::Draft;
    }

    /** May this claim be put on a monthly invoice to the payer? */
    public function isInvoiceable(): bool
    {
        return $this === self::Approved || $this === self::PartiallyApproved;
    }

    public function label(): string
    {
        return match ($this) {
            self::Draft             => 'Not yet submitted',
            self::Submitted         => 'With the payer',
            self::Approved          => 'Approved',
            self::PartiallyApproved => 'Partly approved',
            self::Rejected          => 'Rejected',
            self::Paid              => 'Paid',
        };
    }
}
