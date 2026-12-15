<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Support;

use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\HttpClientResponse;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\PendingRequestContract;

/** The fluent builder of {@see FakeHttpClient}. Immutable, as the contract requires. */
final class FakePendingRequest implements PendingRequestContract
{
    /** @param array<string, string> $headers */
    public function __construct(
        private readonly FakeHttpClient $http,
        private readonly array $headers,
    ) {
    }

    private function with(array $headers): static
    {
        return new self($this->http, $headers + $this->headers);
    }

    public function baseUrl(string $url): static { return $this; }

    /** @param array<string, string> $headers */
    public function withHeaders(array $headers): static { return $this->with($headers); }

    public function withHeader(string $name, string $value): static { return $this->with([$name => $value]); }

    public function withToken(string $token, string $type = 'Bearer'): static
    {
        return $this->with(['Authorization' => $type . ' ' . $token]);
    }

    public function withBasicAuth(string $username, string $password): static
    {
        return $this->with(['Authorization' => 'Basic ' . base64_encode($username . ':' . $password)]);
    }

    public function asJson(): static { return $this; }

    public function asForm(): static { return $this; }

    public function asMultipart(): static { return $this; }

    public function attach(string $name, string $contents, ?string $filename = null): static { return $this; }

    public function acceptJson(): static { return $this; }

    public function timeout(int $seconds): static { return $this; }

    public function connectTimeout(int $seconds): static { return $this; }

    public function retry(int $times): static { return $this; }

    public function retryMethods(array $methods): static { return $this; }

    public function get(string $url, array $query = []): HttpClientResponse
    {
        return $this->http->dispatch('GET', $url, $this->headers, $query);
    }

    public function post(string $url, array $data = []): HttpClientResponse
    {
        return $this->http->dispatch('POST', $url, $this->headers, $data);
    }

    public function put(string $url, array $data = []): HttpClientResponse
    {
        return $this->http->dispatch('PUT', $url, $this->headers, $data);
    }

    public function patch(string $url, array $data = []): HttpClientResponse
    {
        return $this->http->dispatch('PATCH', $url, $this->headers, $data);
    }

    public function delete(string $url, array $data = []): HttpClientResponse
    {
        return $this->http->dispatch('DELETE', $url, $this->headers, $data);
    }

    public function send(string $method, string $url, array $options = []): HttpClientResponse
    {
        return $this->http->dispatch(strtoupper($method), $url, $this->headers, $options);
    }
}
