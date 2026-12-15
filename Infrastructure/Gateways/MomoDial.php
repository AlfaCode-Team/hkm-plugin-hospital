<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Gateways;

/**
 * The outcome of asking a provider to take a payment.
 *
 * Three answers, because they mean three different things to the money:
 *
 *   accepted  the provider took the request; the customer is being asked to approve
 *   refused   the provider said no (a 4xx). Nothing was asked of the customer.
 *   unknown   we could not tell — a timeout, a 5xx, a dropped connection. The
 *             request MAY have reached the phone, so the caller must not treat it
 *             as refused and must not ask the customer to pay again.
 */
final readonly class MomoDial
{
    private function __construct(
        public string $outcome,
        public ?string $providerReference,
        public string $message,
    ) {
    }

    public static function accepted(string $reference, string $message): self
    {
        return new self('accepted', $reference, $message);
    }

    public static function refused(string $message): self
    {
        return new self('refused', null, $message);
    }

    public static function unknown(string $message): self
    {
        return new self('unknown', null, $message);
    }

    public function isAccepted(): bool
    {
        return $this->outcome === 'accepted';
    }

    public function isRefused(): bool
    {
        return $this->outcome === 'refused';
    }
}
