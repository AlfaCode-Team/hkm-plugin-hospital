<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\ValueObjects;

/**
 * Where one collection request has got to.
 *
 *   pending     recorded, not yet dialled out
 *   sent        the provider accepted the request; the customer is being asked to approve
 *   successful  the provider confirmed the money. It may or may not be credited to a bill
 *   failed      the provider refused the request, or reported it failed
 *   cancelled   the cashier withdrew it before the provider confirmed it
 *   timed_out   no confirmation arrived in time
 *   reconciled  an accountant matched a credited collection to the provider's statement
 *
 * The transition rules live here, not in the service, so the service reads as
 * a sequence of questions it can ask this enum.
 */
enum MomoStatus: string
{
    case Pending    = 'pending';
    case Sent       = 'sent';
    case Successful = 'successful';
    case Failed     = 'failed';
    case Cancelled  = 'cancelled';
    case TimedOut   = 'timed_out';
    case Reconciled = 'reconciled';

    /** Still waiting on the provider: the bill may not take a second request. */
    public function isLive(): bool
    {
        return match ($this) {
            self::Pending, self::Sent => true,
            default                   => false,
        };
    }

    /** The provider may still confirm this one, so it is worth asking. */
    public function isConfirmable(): bool
    {
        return match ($this) {
            self::Successful, self::Reconciled => false,
            default                            => true,
        };
    }

    /**
     * Withdrawable by the cashier. A `sent` request is withdrawn only after the
     * provider has been asked and has not confirmed it (see the service).
     */
    public function isCancellable(): bool
    {
        return $this->isLive();
    }

    /**
     * A request that never reached a confirmation may be removed from the lists.
     * A `sent` one may still be paid by the customer, so it is not voidable.
     */
    public function isVoidable(): bool
    {
        return match ($this) {
            self::Failed, self::Cancelled, self::TimedOut => true,
            default                                       => false,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Pending    => 'Not yet sent',
            self::Sent       => 'Waiting for the customer to approve',
            self::Successful => 'Paid',
            self::Failed     => 'Failed',
            self::Cancelled  => 'Cancelled',
            self::TimedOut   => 'Timed out',
            self::Reconciled => 'Reconciled',
        };
    }
}
