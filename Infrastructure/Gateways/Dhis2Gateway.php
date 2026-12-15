<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Gateways;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\GatewayException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\HttpClientPort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\HttpClientResponse;
use Plugins\Hospital\Domain\ValueObjects\Dhis2AuthMode;
use Plugins\Hospital\Domain\ValueObjects\Dhis2Outcome;

/**
 * Sends a return to a DHIS2 instance: `POST {base}/api/dataValueSets`.
 *
 * THE HTTP CLIENT IS OPTIONAL. See Provider::requires(): a deployment without
 * the HttpClient plugin boots and generates, downloads and prints returns. Only
 * {@see postDataValues()} needs the port, and {@see available()} says so before
 * anything is written, so a refusal never leaves a return half-sent.
 *
 * NO LIVE CALL IS MADE BY THE TESTS. They substitute a HttpClientPort.
 *
 * THE CREDENTIAL TRAVELS IN A HEADER OR AN AUTH FIELD, NEVER IN THE URL, because
 * a URL is logged by every proxy between here and the instance (the same rule as
 * SyncService, SYNC-10). It is not written into any exception message either.
 *
 * ANSWER MAPPING (ASSUMPTION, NOT VERIFIED AGAINST A LIVE INSTANCE)
 *   2xx, status SUCCESS                  accepted
 *   2xx, any other status                rejected, with DHIS2's description
 *   4xx                                  rejected: the instance refused the body
 *   5xx, timeout, connection failure     unknown: it may have been stored
 */
final class Dhis2Gateway
{
    private const string PATH       = '/api/dataValueSets';
    private const int TIMEOUT       = 30;
    private const int CONNECT_LIMIT = 10;

    public function __construct(
        private readonly ?HttpClientPort $http = null,
    ) {
    }

    public function available(): bool
    {
        return $this->http !== null;
    }

    /**
     * @param array<string, mixed> $payload  a dataValueSets body
     * @throws GatewayException  when no HTTP client is installed; nothing is sent
     */
    public function postDataValues(string $baseUrl, Dhis2AuthMode $mode, ?string $username, string $secret, array $payload): Dhis2Answer
    {
        if ($this->http === null) {
            throw new GatewayException(
                'Sending to DHIS2 needs an HTTP client on this server, and none is installed. Nothing was sent. Download the CSV or the DHIS2 JSON and send it from a machine that can reach the instance.',
                layer: 'gateway.dhis2.http',
            );
        }

        $url  = rtrim($baseUrl, '/') . self::PATH;
        $host = (string) (parse_url($url, PHP_URL_HOST) ?? '');

        try {
            $pending = $this->http->pending()
                ->acceptJson()
                ->asJson()
                ->timeout(self::TIMEOUT)
                ->connectTimeout(self::CONNECT_LIMIT);

            $pending = $mode === Dhis2AuthMode::Basic
                ? $pending->withBasicAuth((string) $username, $secret)
                : $pending->withHeader('Authorization', 'ApiToken ' . $secret);

            $response = $pending->post($url, $payload);
        } catch (\Throwable) {
            // The host is named so the message says WHICH instance did not answer;
            // the path, the body and the credential are not.
            return new Dhis2Answer(
                Dhis2Outcome::Unknown,
                sprintf('No answer from the DHIS2 instance at %s. Check the address and the network.', $host),
                '',
                0,
            );
        }

        return self::interpret($response);
    }

    /** Reads an answer into an outcome. Public and pure so it can be tested without a client. */
    public static function interpret(HttpClientResponse $response): Dhis2Answer
    {
        $status = $response->status();
        $body   = mb_substr($response->body(), 0, Dhis2Answer::BODY_LIMIT);
        $json   = $response->json();
        $json   = \is_array($json) ? $json : [];

        $description = isset($json['description']) && \is_string($json['description'])
            ? trim($json['description'])
            : '';

        if ($status >= 200 && $status < 300) {
            if (($json['status'] ?? null) === 'SUCCESS') {
                return new Dhis2Answer(Dhis2Outcome::Accepted, $description !== '' ? $description : 'Accepted.', $body, $status);
            }

            return new Dhis2Answer(
                Dhis2Outcome::Rejected,
                $description !== '' ? $description : 'DHIS2 imported the return with conflicts.',
                $body,
                $status,
            );
        }

        if ($status >= 400 && $status < 500) {
            return new Dhis2Answer(
                Dhis2Outcome::Rejected,
                sprintf('DHIS2 refused the return (HTTP %d)%s.', $status, $description !== '' ? ': ' . $description : ''),
                $body,
                $status,
            );
        }

        return new Dhis2Answer(
            Dhis2Outcome::Unknown,
            sprintf('DHIS2 answered HTTP %d, so the outcome is not known. Check the instance before sending again.', $status),
            $body,
            $status,
        );
    }
}
