<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Support;

use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\HttpClientPort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\HttpClientResponse;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\PendingRequestContract;

/**
 * An HttpClientPort that never leaves the process.
 *
 * Every request is RECORDED and answered by `$respond`, a closure the test
 * writes. No socket is opened, so no test can reach a provider — the mobile
 * money suite cannot make a live call even by accident.
 *
 * @phpstan-type Responder callable(string, string, array<string, string>, mixed): HttpClientResponse
 */
final class FakeHttpClient implements HttpClientPort
{
    /** @var list<array{method: string, url: string, headers: array<string, string>, body: mixed}> */
    public array $sent = [];

    /** @var callable(string, string, array<string, string>, mixed): HttpClientResponse */
    public $respond;

    public function __construct()
    {
        $this->respond = static fn(): HttpClientResponse => new HttpClientResponse(500, '');
    }

    /** @param array<string, string> $headers */
    public function dispatch(string $method, string $url, array $headers, mixed $body): HttpClientResponse
    {
        $this->sent[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];

        return ($this->respond)($method, $url, $headers, $body);
    }

    /** How many requests went to a URL containing `$needle`, with `$method`. */
    public function count(string $method, string $needle): int
    {
        return count(array_filter(
            $this->sent,
            static fn(array $s): bool => $s['method'] === $method && str_contains($s['url'], $needle),
        ));
    }

    public function request(string $method, string $url, array $options = []): HttpClientResponse
    {
        return $this->dispatch(strtoupper($method), $url, [], $options['json'] ?? null);
    }

    public function get(string $url, array $query = []): HttpClientResponse
    {
        return $this->dispatch('GET', $url, [], $query);
    }

    public function post(string $url, array $data = []): HttpClientResponse
    {
        return $this->dispatch('POST', $url, [], $data);
    }

    public function put(string $url, array $data = []): HttpClientResponse
    {
        return $this->dispatch('PUT', $url, [], $data);
    }

    public function patch(string $url, array $data = []): HttpClientResponse
    {
        return $this->dispatch('PATCH', $url, [], $data);
    }

    public function delete(string $url, array $data = []): HttpClientResponse
    {
        return $this->dispatch('DELETE', $url, [], $data);
    }

    public function pending(): PendingRequestContract
    {
        return new FakePendingRequest($this, []);
    }
}
