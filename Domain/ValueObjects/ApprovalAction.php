<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\ValueObjects;

/**
 * The things nobody does on their own.
 *
 * Transcribed from the fifteen entries under `Tools → Authorizations` in the
 * system this replaces, which is not a coincidence: that list is a decade of
 * a hospital finding out which actions cause arguments.
 *
 * Each case answers two questions that are NOT the same:
 *
 *   • {@see minimumApprover()} — who is senior enough to say yes;
 *   • {@see selfApprovable()}  — whether the person asking may be that person.
 *
 * An owner may approve anything, but there are a handful of actions where
 * even an owner approving their own request defeats the point, because the
 * whole purpose is that a second pair of eyes saw it.
 */
enum ApprovalAction: string
{
    // Money
    case WriteOffBill       = 'bill.write_off';
    case ReverseInvoice     = 'bill.reverse';
    case CancelPayment      = 'payment.cancel';
    case ChangeBillMode     = 'bill.change_mode';
    case RecallInvoiced     = 'bill.recall_items';

    // Prices
    case UpdateBasePrice    = 'price.update_base';
    case UpdateCustomPrice  = 'price.update_custom';
    case ApprovePriceChange = 'price.approve_change';
    case BulkPriceIncrease  = 'price.bulk_increase';

    // Clinical
    case ReverseClinicalNote = 'clinical.reverse_note';
    case OpenClosedVisit     = 'visit.reopen';
    case UpdateVisit         = 'visit.update';

    // Records
    case MergePatients      = 'patient.merge';
    case ViewPrivatePatient = 'patient.view_private';

    // Stock
    case TransferAllStock   = 'stock.transfer_all';
    case UpdateReorderLevel = 'stock.update_reorder';
    case WriteOffStock      = 'stock.write_off';

    public static function parse(string $value): self
    {
        return self::tryFrom(strtolower(trim($value)))
            ?? throw new \DomainException(sprintf(
                'Unknown approval action "%s". Expected one of: %s.',
                $value,
                implode(', ', array_column(self::cases(), 'value')),
            ));
    }

    /** The least senior role that may decide this. */
    public function minimumApprover(): Role
    {
        return match ($this) {
            // Only the owner writes money off or merges two people's records.
            // Both are irreversible in the way that matters: the first loses
            // revenue, the second loses a history.
            self::WriteOffBill, self::MergePatients, self::BulkPriceIncrease => Role::Owner,
            default => Role::Admin,
        };
    }

    /**
     * May the person asking also be the person approving?
     *
     * False wherever the point of the approval is that SOMEBODY ELSE saw it.
     * An admin reopening a closed visit to correct a typo is ordinary; an
     * admin writing off their own till shortage is the thing this prevents.
     */
    public function selfApprovable(): bool
    {
        return match ($this) {
            self::WriteOffBill, self::CancelPayment, self::ReverseInvoice,
            self::MergePatients, self::WriteOffStock, self::ReverseClinicalNote => false,
            default => true,
        };
    }

    /**
     * How long an approval stays usable.
     *
     * Short, because an approval is permission to do something NOW, in front
     * of the person who gave it. A day-long token is a standing permission
     * that nobody remembers issuing.
     */
    public function validMinutes(): int
    {
        return match ($this) {
            self::ViewPrivatePatient => 60,
            self::MergePatients      => 30,
            default                  => 120,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::WriteOffBill        => 'Write off a bill',
            self::ReverseInvoice      => 'Reverse an invoice',
            self::CancelPayment       => 'Cancel a payment',
            self::ChangeBillMode      => 'Change how a visit is billed',
            self::RecallInvoiced      => 'Recall invoiced items',
            self::UpdateBasePrice     => 'Change a base price',
            self::UpdateCustomPrice   => 'Change a custom price',
            self::ApprovePriceChange  => 'Approve a price change',
            self::BulkPriceIncrease   => 'Raise a whole category of prices',
            self::ReverseClinicalNote => 'Reverse a clinical note',
            self::OpenClosedVisit     => 'Reopen a closed visit',
            self::UpdateVisit         => 'Change a visit after the fact',
            self::MergePatients       => 'Merge two patient records',
            self::ViewPrivatePatient  => 'Open a private patient record',
            self::TransferAllStock    => 'Move a whole store',
            self::UpdateReorderLevel  => 'Change re-order levels',
            self::WriteOffStock       => 'Write off stock',
        };
    }
}
