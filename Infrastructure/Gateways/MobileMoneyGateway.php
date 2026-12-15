<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Gateways;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\GatewayException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\HttpClientPort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\HttpClientResponse;
use Plugins\Hospital\Domain\Services\MobileMoneyRules;
use Plugins\Hospital\Domain\ValueObjects\MomoProvider;

/**
 * The only class in this module that speaks to MTN or Airtel.
 *
 * It holds no state and touches no table. It takes domain values in, returns
 * {@see MomoDial} and {@see MomoReport} out, and translates EVERY failure into
 * one of those or a GatewayException — no transport exception leaves this class.
 *
 * ═══════════════════════════════════════════════════════════════════════════
 * WHAT IS VERIFIED AND WHAT IS NOT
 * ═══════════════════════════════════════════════════════════════════════════
 * The request and response SHAPES below — the paths, the header names, the body
 * fields, the status words (SUCCESSFUL, TS, …), the currency for a sandbox — are
 * written from memory of the providers' public documentation and have NOT been
 * checked against live API documentation or a live sandbox from this codebase.
 * Each one is marked UNVERIFIED where it is written. Until someone runs them
 * against a provider sandbox and records the real responses, a payment through
 * this gateway is untested code talking to a service it has never been seen to
 * work with.
 *
 * What IS exercised by the test suite is the code around the shapes: that a
 * refusal is a refusal, that a timeout is `unknown` and not `refused`, that a
 * missing HTTP client is said plainly, and that no secret reaches an exception.
 *
 * NO LIVE CALL HAS BEEN MADE. Every test substitutes a fake HttpClientPort.
 * ═══════════════════════════════════════════════════════════════════════════
 *
 * THE HTTP CLIENT IS OPTIONAL. See Provider::requires(): `http.client` is not a
 * declared dependency, so this class takes a nullable port and says so plainly
 * when asked to dial out without one.
 */
final class MobileMoneyGateway
{
    /** UGX is quoted in whole shillings by both networks. UNVERIFIED for MTN sandbox, which may insist on EUR. */
    public const string CURRENCY = 'UGX';

    private const int TIMEOUT_SECONDS = 20;

    public function __construct(
        private readonly ?HttpClientPort $http = null,
    ) {
    }

    public function canDialOut(): bool
    {
        return $this->http !== null;
    }

    /**
     * Ask the provider to take a payment from a phone.
     *
     * Never throws for an expected outcome. The caller distinguishes accepted,
     * refused and unknown, because "unknown" must not be treated as "refused".
     */
    public function requestPayment(
        MomoConnection $connection,
        string $reference,
        string $msisdn,
        int $amount,
        string $note,
    ): MomoDial {
        try {
            return match ($connection->provider) {
                MomoProvider::Mtn    => $this->mtnRequestToPay($connection, $reference, $msisdn, $amount, $note),
                MomoProvider::Airtel => $this->airtelCollect($connection, $reference, $msisdn, $amount, $note),
            };
        } catch (GatewayException $e) {
            return MomoDial::unknown($e->getMessage());
        } catch (\Throwable $e) {
            return MomoDial::unknown(sprintf('The %s request could not be completed.', $connection->provider->label()));
        }
    }

    /**
     * Ask the provider what it knows about one of our references.
     *
     * This is the ONLY evidence a payment is credited on. A callback from the
     * provider starts a status check; it does not confirm anything on its own.
     */
    public function queryStatus(MomoConnection $connection, string $reference): MomoReport
    {
        try {
            return match ($connection->provider) {
                MomoProvider::Mtn    => $this->mtnStatus($connection, $reference),
                MomoProvider::Airtel => $this->airtelStatus($connection, $reference),
            };
        } catch (GatewayException $e) {
            return MomoReport::unknown($e->getMessage());
        } catch (\Throwable) {
            return MomoReport::unknown(sprintf('The %s status check could not be completed.', $connection->provider->label()));
        }
    }

    /**
     * Check that the provider accepts these credentials. Throws a GatewayException
     * with a sentence the administrator can act on when it does not.
     */
    public function verifyCredentials(MomoConnection $connection): void
    {
        // Obtaining a token is the cheapest call that proves the secret is right.
        $this->token($connection);
    }

    /**
     * The reference the provider says a callback is about, or null when the body
     * does not say. Parses nothing else: the body is never believed for an amount
     * or a status.
     *
     * UNVERIFIED: the callback body field names below are from memory.
     */
    public function referenceFromCallback(MomoProvider $provider, string $rawBody): ?string
    {
        $decoded = json_decode($rawBody, true);

        if (!is_array($decoded)) {
            return null;
        }

        // UNVERIFIED. MTN: the externalId we sent. Airtel: the transaction id we sent.
        $candidate = match ($provider) {
            MomoProvider::Mtn    => $decoded['externalId'] ?? $decoded['referenceId'] ?? null,
            MomoProvider::Airtel => is_array($decoded['transaction'] ?? null)
                ? ($decoded['transaction']['id'] ?? null)
                : null,
        };

        if (!is_string($candidate) || preg_match('/^[A-Za-z0-9-]{1,64}$/', $candidate) !== 1) {
            return null;
        }

        return $candidate;
    }

    // ── MTN MoMo Collections ─────────────────────────────────────────────────
    // UNVERIFIED throughout this section: paths, headers, body and status words.

    private function mtnRequestToPay(
        MomoConnection $c,
        string $reference,
        string $msisdn,
        int $amount,
        string $note,
    ): MomoDial {
        $token = $this->token($c);

        // UNVERIFIED. The reference must be a UUID for MTN, which is why our
        // own reference is generated as one.
        $response = $this->send('POST', $c->baseUrl . '/collection/v1_0/requesttopay', $this->mtnHeaders($c, $token) + [
            'X-Reference-Id' => $reference,
        ], [
            'amount'       => (string) $amount,
            'currency'     => self::CURRENCY,
            'externalId'   => $reference,
            'payer'        => ['partyIdType' => 'MSISDN', 'partyId' => $msisdn],
            'payerMessage' => mb_substr($note, 0, 160),
            'payeeNote'    => mb_substr($note, 0, 160),
        ]);

        return $this->dialOutcome($c->provider, $response, $reference);
    }

    private function mtnStatus(MomoConnection $c, string $reference): MomoReport
    {
        $token    = $this->token($c);
        $response = $this->send('GET', $c->baseUrl . '/collection/v1_0/requesttopay/' . rawurlencode($reference), $this->mtnHeaders($c, $token));

        if ($response->status() === 404) {
            return MomoReport::unknown('The provider has no record of this request.');
        }

        $this->requireOk($response, 'MTN status');
        $body = $response->json();
        $body = is_array($body) ? $body : [];

        // UNVERIFIED status words.
        $state = match (strtoupper((string) ($body['status'] ?? ''))) {
            'SUCCESSFUL' => 'successful',
            'FAILED'     => 'failed',
            'PENDING'    => 'pending',
            default      => 'unknown',
        };

        return MomoReport::of(
            $state,
            MobileMoneyRules::wholeShillings($body['amount'] ?? null),
            is_string($body['currency'] ?? null) ? $body['currency'] : null,
            $state === 'unknown' ? 'The provider reported a status this system does not recognise.' : 'The provider reported '.strtolower((string) $body['status']).'.',
        );
    }

    /** @return array<string, string> */
    private function mtnHeaders(MomoConnection $c, string $token): array
    {
        $headers = [
            'Authorization' => 'Bearer ' . $token,
            'Content-Type'  => 'application/json',
        ];

        if ($c->subscriptionKey !== null) {
            $headers['Ocp-Apim-Subscription-Key'] = $c->subscriptionKey;
        }

        // UNVERIFIED. Sandbox targets the `sandbox` environment; for live, the
        // shortcode is sent as configured by the administrator.
        $target = $c->environment->value === 'sandbox' ? 'sandbox' : $c->shortcode;

        if ($target !== null && $target !== '') {
            $headers['X-Target-Environment'] = $target;
        }

        return $headers;
    }

    private function mtnToken(MomoConnection $c): string
    {
        // UNVERIFIED: a Basic credential of API user and API key against the
        // collection token endpoint.
        $headers = [
            'Authorization' => 'Basic ' . base64_encode(($c->clientId ?? '') . ':' . $c->clientSecret),
        ];

        if ($c->subscriptionKey !== null) {
            $headers['Ocp-Apim-Subscription-Key'] = $c->subscriptionKey;
        }

        $response = $this->send('POST', $c->baseUrl . '/collection/token/', $headers);
        $this->requireOk($response, 'MTN token');

        return $this->accessToken($response, 'MTN');
    }

    // ── Airtel Money Open API ────────────────────────────────────────────────
    // UNVERIFIED throughout this section.

    private function airtelCollect(
        MomoConnection $c,
        string $reference,
        string $msisdn,
        int $amount,
        string $note,
    ): MomoDial {
        $token = $this->token($c);

        // UNVERIFIED. Airtel takes the subscriber number without the country code.
        $response = $this->send('POST', $c->baseUrl . '/merchant/v2/payments/', $this->airtelHeaders($token), [
            'reference'  => mb_substr($note, 0, 100),
            'subscriber' => ['country' => 'UG', 'currency' => self::CURRENCY, 'msisdn' => substr($msisdn, 3)],
            'transaction' => [
                'amount'   => $amount,
                'country'  => 'UG',
                'currency' => self::CURRENCY,
                'id'       => $reference,
            ],
        ]);

        return $this->dialOutcome($c->provider, $response, $reference);
    }

    private function airtelStatus(MomoConnection $c, string $reference): MomoReport
    {
        $token    = $this->token($c);
        $response = $this->send('GET', $c->baseUrl . '/standard/v1/payments/' . rawurlencode($reference), $this->airtelHeaders($token));

        if ($response->status() === 404) {
            return MomoReport::unknown('The provider has no record of this request.');
        }

        $this->requireOk($response, 'Airtel status');
        $body        = $response->json();
        $transaction = is_array($body) && is_array($body['data'] ?? null) && is_array($body['data']['transaction'] ?? null)
            ? $body['data']['transaction']
            : [];

        // UNVERIFIED status codes: TS success, TF failed, TIP in progress.
        $code  = strtoupper((string) ($transaction['status'] ?? ''));
        $state = match ($code) {
            'TS'    => 'successful',
            'TF', 'TA' => 'failed',
            'TIP'   => 'pending',
            default => 'unknown',
        };

        return MomoReport::of(
            $state,
            MobileMoneyRules::wholeShillings($transaction['amount'] ?? null),
            self::CURRENCY,
            $state === 'unknown' ? 'The provider reported a status this system does not recognise.' : 'The provider reported status '.$code.'.',
        );
    }

    /** @return array<string, string> */
    private function airtelHeaders(string $token): array
    {
        // UNVERIFIED: the country and currency headers.
        return [
            'Authorization' => 'Bearer ' . $token,
            'Accept'        => 'application/json',
            'Content-Type'  => 'application/json',
            'X-Country'     => 'UG',
            'X-Currency'    => self::CURRENCY,
        ];
    }

    private function airtelToken(MomoConnection $c): string
    {
        // UNVERIFIED: client credentials grant.
        $response = $this->send('POST', $c->baseUrl . '/auth/oauth2/token', [
            'Accept' => 'application/json',
        ], [
            'client_id'     => $c->clientId ?? '',
            'client_secret' => $c->clientSecret,
            'grant_type'    => 'client_credentials',
        ]);
        $this->requireOk($response, 'Airtel token');

        return $this->accessToken($response, 'Airtel');
    }

    // ── Shared ───────────────────────────────────────────────────────────────

    private function token(MomoConnection $c): string
    {
        return match ($c->provider) {
            MomoProvider::Mtn    => $this->mtnToken($c),
            MomoProvider::Airtel => $this->airtelToken($c),
        };
    }

    private function dialOutcome(MomoProvider $provider, HttpClientResponse $response, string $reference): MomoDial
    {
        $status = $response->status();

        if ($status >= 200 && $status < 300) {
            return MomoDial::accepted($reference, sprintf(
                'The %s request was accepted. The customer is being asked to approve it on their phone.',
                $provider->label(),
            ));
        }

        if ($status >= 400 && $status < 500) {
            // A definitive "no". Nothing reached the phone, so the cashier may
            // try again. The provider's own message is NOT copied: it can echo
            // back account details, and this text goes on a screen.
            return MomoDial::refused(sprintf('%s refused the request (HTTP %d).', $provider->label(), $status));
        }

        // 5xx or anything else: the request may or may not have been taken.
        throw new GatewayException(
            sprintf('%s did not answer clearly (HTTP %d). Check the status before asking the customer to pay again.', $provider->label(), $status),
            layer: 'gateway.momo.dial',
            context: ['provider' => $provider->value, 'status' => $status],
        );
    }

    /**
     * @param  array<string, string>      $headers
     * @param  array<string, mixed>|null  $json
     */
    private function send(string $method, string $url, array $headers, ?array $json = null): HttpClientResponse
    {
        if ($this->http === null) {
            throw new GatewayException(
                'Mobile money is not connected: this server has no HTTP client installed.',
                layer: 'gateway.momo.http',
            );
        }

        // The host is named in the context so a log can say WHICH provider was
        // unreachable. The path and query are not — they carry the reference.
        $host = (string) (parse_url($url, PHP_URL_HOST) ?? '');

        try {
            $pending = $this->http->pending()
                ->withHeaders($headers)
                ->acceptJson()
                ->timeout(self::TIMEOUT_SECONDS);

            return $method === 'GET'
                ? $pending->get($url)
                : $pending->asJson()->post($url, $json ?? []);
        } catch (\Throwable $e) {
            throw new GatewayException(
                'The mobile money provider could not be reached.',
                layer:    'gateway.momo.http',
                context:  ['host' => $host],
                previous: $e,
            );
        }
    }

    private function requireOk(HttpClientResponse $response, string $what): void
    {
        if ($response->status() < 200 || $response->status() >= 300) {
            throw new GatewayException(
                sprintf('The provider refused %s (HTTP %d).', $what, $response->status()),
                layer:   'gateway.momo.' . strtolower(str_replace(' ', '_', $what)),
                context: ['status' => $response->status()],
            );
        }
    }

    private function accessToken(HttpClientResponse $response, string $provider): string
    {
        $body  = $response->json();
        $token = is_array($body) ? ($body['access_token'] ?? null) : null;

        if (!is_string($token) || $token === '') {
            throw new GatewayException(
                sprintf('%s did not issue an access token. Check the API credentials.', $provider),
                layer: 'gateway.momo.token',
            );
        }

        return $token;
    }
}
