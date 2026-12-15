<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Gateways;

use Plugins\Hospital\Domain\ValueObjects\MomoEnvironment;
use Plugins\Hospital\Domain\ValueObjects\MomoProvider;

/**
 * Everything the gateway needs to speak to one provider account, with the
 * secrets DECRYPTED.
 *
 * Built by the service from a provider row, used for one call and dropped. It
 * is never stored, logged, returned, or put in an exception message — the
 * gateway's error text names the provider and the HTTP status, never a value
 * from this object.
 */
final readonly class MomoConnection
{
    public function __construct(
        public MomoProvider $provider,
        public MomoEnvironment $environment,
        public string $baseUrl,
        public ?string $clientId,
        public string $clientSecret,
        public ?string $subscriptionKey,
        public ?string $shortcode,
    ) {
    }

    public function __debugInfo(): array
    {
        // A var_dump or an exception trace must not print a secret.
        return [
            'provider'    => $this->provider->value,
            'environment' => $this->environment->value,
            'baseUrl'     => $this->baseUrl,
            'secrets'     => '[redacted]',
        ];
    }
}
