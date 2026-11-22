<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Unit\EventId;

use Axitrace\OpenCart\Core\EventId\Ga4TransactionEventId;
use PHPUnit\Framework\TestCase;

/**
 * The vectors are the five pairs of event-worker's Ga4TransactionEventIdParityTest, produced by the
 * web SDK's own uuidV5: the server, the SDK and this extension must derive one id per order.
 *
 * @covers \Axitrace\OpenCart\Core\EventId\Ga4TransactionEventId
 */
final class Ga4TransactionEventIdTest extends TestCase
{
    /**
     * @return array<string, array{string, string, string}>
     */
    public function parityVectors(): array
    {
        $lines = file(__DIR__ . '/../../fixtures/ga4_uuid_parity_vector.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        self::assertIsArray($lines);

        $vectors = [];
        foreach ($lines as $line) {
            $pair = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($pair);
            $vectors[$pair[0] . ' / ' . $pair[1]] = [(string) $pair[0], (string) $pair[1], (string) $pair[2]];
        }

        return $vectors;
    }

    /**
     * @dataProvider parityVectors
     */
    public function testMatchesTheWebSdkAndTheServer(string $publicKey, string $transactionId, string $expected): void
    {
        self::assertSame($expected, Ga4TransactionEventId::fromTransaction($publicKey, $transactionId));
    }

    public function testTheFixtureHoldsAllFivePairs(): void
    {
        self::assertCount(5, $this->parityVectors());
    }

    public function testIsScopedByTheWorkspace(): void
    {
        self::assertNotSame(
            Ga4TransactionEventId::fromTransaction('pk_a', '1041'),
            Ga4TransactionEventId::fromTransaction('pk_b', '1041')
        );
    }

    public function testIsAVersion5Uuid(): void
    {
        self::assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-5[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            Ga4TransactionEventId::fromTransaction('pk_live_0123456789abcdef0123456789abcdef', '1')
        );
    }

    public function testRefusesAMalformedNamespace(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Ga4TransactionEventId::uuidV5('not-a-uuid', 'x');
    }
}
