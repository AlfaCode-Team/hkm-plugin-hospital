<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Integration;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\GatewayException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\HttpClientPort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\HttpClientResponse;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\PendingRequestContract;
use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Domain\ValueObjects\Dhis2AuthMode;
use Plugins\Hospital\Domain\ValueObjects\Dhis2Outcome;
use Plugins\Hospital\Infrastructure\Gateways\Dhis2Gateway;

/**
 * The DHIS2 gateway with NO network. The HTTP client is a mock; the answer
 * mapping is tested through the pure interpret() method. Nothing here reaches
 * a real instance, and the answer mapping is an ASSUMPTION until a live
 * DHIS2 has confirmed it.
 */
final class Dhis2GatewayTest extends TestCase
{
    private const string TOKEN = 'd2pat_TESTONLY_0123456789';

    public function test_without_an_http_client_nothing_is_sent_and_the_refusal_says_so(): void
    {
        $gateway = new Dhis2Gateway(null);

        $this->assertFalse($gateway->available());

        $this->expectException(GatewayException::class);
        $this->expectExceptionMessage('Nothing was sent');

        $gateway->postDataValues('https://dhis.example.org', Dhis2AuthMode::Token, null, self::TOKEN, []);
    }

    public function test_a_success_status_is_accepted(): void
    {
        $answer = Dhis2Gateway::interpret(new HttpClientResponse(200, '{"status":"SUCCESS","description":"Import done"}'));

        $this->assertSame(Dhis2Outcome::Accepted, $answer->outcome);
        $this->assertSame('Import done', $answer->summary);
        $this->assertSame(200, $answer->httpStatus);
    }

    public function test_a_2xx_that_is_not_success_is_rejected_with_dhis2s_words(): void
    {
        $answer = Dhis2Gateway::interpret(new HttpClientResponse(
            200,
            '{"status":"WARNING","description":"Conflicts found","conflicts":[]}',
        ));

        $this->assertSame(Dhis2Outcome::Rejected, $answer->outcome);
        $this->assertSame('Conflicts found', $answer->summary);
    }

    public function test_a_4xx_is_rejected_and_names_the_status(): void
    {
        $answer = Dhis2Gateway::interpret(new HttpClientResponse(409, '{"description":"Org unit not found"}'));

        $this->assertSame(Dhis2Outcome::Rejected, $answer->outcome);
        $this->assertSame('DHIS2 refused the return (HTTP 409): Org unit not found.', $answer->summary);
    }

    public function test_a_5xx_is_unknown_because_the_figures_may_have_been_stored(): void
    {
        $answer = Dhis2Gateway::interpret(new HttpClientResponse(503, '<html>maintenance</html>'));

        $this->assertSame(Dhis2Outcome::Unknown, $answer->outcome);
        $this->assertSame(503, $answer->httpStatus);
        $this->assertStringContainsString('not known', $answer->summary);
    }

    public function test_the_token_travels_in_an_authorization_header_and_never_in_the_url(): void
    {
        $response = new HttpClientResponse(200, '{"status":"SUCCESS"}');

        $pending = $this->createMock(PendingRequestContract::class);
        $pending->method('acceptJson')->willReturnSelf();
        $pending->method('asJson')->willReturnSelf();
        $pending->method('timeout')->willReturnSelf();
        $pending->method('connectTimeout')->willReturnSelf();
        $pending->expects(self::once())
            ->method('withHeader')
            ->with('Authorization', 'ApiToken ' . self::TOKEN)
            ->willReturnSelf();
        $pending->expects(self::once())
            ->method('post')
            ->with('https://dhis.example.org/api/dataValueSets', ['dataSet' => 'x'])
            ->willReturn($response);

        $http = $this->createStub(HttpClientPort::class);
        $http->method('pending')->willReturn($pending);

        $answer = (new Dhis2Gateway($http))->postDataValues(
            'https://dhis.example.org/',
            Dhis2AuthMode::Token,
            null,
            self::TOKEN,
            ['dataSet' => 'x'],
        );

        $this->assertSame(Dhis2Outcome::Accepted, $answer->outcome);
    }

    public function test_a_transport_failure_is_unknown_and_names_only_the_host(): void
    {
        $pending = $this->createStub(PendingRequestContract::class);
        $pending->method('acceptJson')->willReturnSelf();
        $pending->method('asJson')->willReturnSelf();
        $pending->method('timeout')->willReturnSelf();
        $pending->method('connectTimeout')->willReturnSelf();
        $pending->method('withBasicAuth')->willReturnSelf();
        $pending->method('post')->willThrowException(new \RuntimeException('curl 28 at ' . self::TOKEN));

        $http = $this->createStub(HttpClientPort::class);
        $http->method('pending')->willReturn($pending);

        $answer = (new Dhis2Gateway($http))->postDataValues(
            'https://dhis.example.org',
            Dhis2AuthMode::Basic,
            'svc-user',
            self::TOKEN,
            [],
        );

        $this->assertSame(Dhis2Outcome::Unknown, $answer->outcome);
        $this->assertSame('No answer from the DHIS2 instance at dhis.example.org. Check the address and the network.', $answer->summary);
        $this->assertStringNotContainsString(self::TOKEN, $answer->summary);
        $this->assertStringNotContainsString(self::TOKEN, $answer->body);
    }
}
