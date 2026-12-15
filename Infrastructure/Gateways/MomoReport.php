<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Gateways;

/**
 * What a provider says about one request when it is asked.
 *
 * `state` is one of: successful | failed | pending | unknown. `unknown` covers a
 * request the provider does not know, a bad answer and an unreachable provider
 * alike — none of them is a confirmation, and none of them is a refusal.
 */
final readonly class MomoReport
{
    private function __construct(
        public string $state,
        public ?int $amount,
        public ?string $currency,
        public string $message,
    ) {
    }

    public static function of(string $state, ?int $amount, ?string $currency, string $message): self
    {
        return new self($state, $amount, $currency, $message);
    }

    public static function unknown(string $message): self
    {
        return new self('unknown', null, null, $message);
    }

    public function isSuccessful(): bool
    {
        return $this->state === 'successful';
    }

    public function isFailed(): bool
    {
        return $this->state === 'failed';
    }
}
