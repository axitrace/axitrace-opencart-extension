<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Unit\Http;

use Axitrace\OpenCart\Core\Adapter\HttpResponse;
use Axitrace\OpenCart\Core\Http\CurlTransport;
use Axitrace\OpenCart\Core\Http\DeliveryOutcome;
use Axitrace\OpenCart\Core\Http\IngestionClient;
use Axitrace\OpenCart\Core\Http\SecretKeyRejectedException;
use Axitrace\OpenCart\Tests\Support\FakeHttpTransport;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Axitrace\OpenCart\Core\Http\IngestionClient
 * @covers \Axitrace\OpenCart\Core\Http\DeliveryResult
 * @covers \Axitrace\OpenCart\Core\Http\DeliveryOutcome
 * @covers \Axitrace\OpenCart\Core\Http\CurlTransport
 */
final class IngestionClientTest extends TestCase
{
    private const SK = 'sk_' . 'live_0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

    /**
     * @return array<array-key, array{int, bool, string}>
     */
    public function statuses(): array
    {
        return [
            '200' => [200, false, DeliveryOutcome::SENT],
            '202' => [202, true, DeliveryOutcome::SENT],
            '401 keyless' => [401, false, DeliveryOutcome::PUBLIC_KEY_REJECTED],
            '400' => [400, false, DeliveryOutcome::REJECTED],
            '413' => [413, false, DeliveryOutcome::REJECTED],
            '415' => [415, false, DeliveryOutcome::REJECTED],
            '408' => [408, false, DeliveryOutcome::RETRY],
            '429' => [429, false, DeliveryOutcome::RETRY],
            '503' => [503, false, DeliveryOutcome::RETRY],
            '404 proxy' => [404, false, DeliveryOutcome::RETRY],
        ];
    }

    /**
     * @dataProvider statuses
     */
    public function testStatusMapping(int $status, bool $withKey, string $expected): void
    {
        self::assertSame($expected, IngestionClient::map($status, $withKey));
    }

    public function testRequestShape(): void
    {
        $http = (new FakeHttpTransport())->willAnswer(new HttpResponse(200, ['X-AxiTrace-Cost-Key' => 'unverified']));
        $result = (new IngestionClient($http))->sendPixel('https://stat.axitrace.com/', ['event' => 'transaction.charge', 'value' => 1.0], self::SK);

        self::assertTrue($result->isSent());
        self::assertSame('unverified', $result->costKeyHeader());
        self::assertSame('https://stat.axitrace.com/v1/plugin/pixel', $http->requests[0]['url']);
        self::assertSame('Basic ' . base64_encode(self::SK . ':'), $http->requests[0]['headers']['Authorization']);
        self::assertSame('{"event":"transaction.charge","value":1.0}', $http->requests[0]['body']);
    }

    public function testTransportErrorIsARetryAndA401WithKeyThrows(): void
    {
        $http = (new FakeHttpTransport())->willAnswer(HttpResponse::transportError('cURL error 28: timeout'), new HttpResponse(401));
        $client = new IngestionClient($http);

        $result = $client->sendPixel('https://stat.axitrace.com', [], '');
        self::assertSame(DeliveryOutcome::RETRY, $result->outcome());
        self::assertStringContainsString('timeout', $result->error());

        $this->expectException(SecretKeyRejectedException::class);
        $client->sendRefund('https://stat.axitrace.com', [], self::SK);
    }

    public function testRefundsNeedTheKey(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new IngestionClient(new FakeHttpTransport()))->sendRefund('https://stat.axitrace.com', [], '');
    }

    public function testUnitCostsAreStripped(): void
    {
        $payload = ['data' => ['products' => [['productId' => '1', 'unitCost' => ['amount' => 1.0]]]]];

        self::assertSame(['data' => ['products' => [['productId' => '1']]]], IngestionClient::withoutUnitCosts($payload));
    }

    public function testCurlTransportNeverThrows(): void
    {
        $transport = new CurlTransport('AxiTrace-OpenCart/test');

        self::assertTrue($transport->post('file:///etc/passwd', [], '', 1, 1)->isTransportError());
        $closed = $transport->post('http://127.0.0.1:9/', [], '{}', 1, 1);
        self::assertSame(0, $closed->status());
        self::assertStringContainsString('cURL error', $closed->error());
    }
}
