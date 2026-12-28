<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Unit\Normalizer;

use Axitrace\OpenCart\Core\Cost\UnitCostResolver;
use Axitrace\OpenCart\Core\Normalizer\ConversionValueBasis;
use Axitrace\OpenCart\Core\Normalizer\OrderEventNormalizer;
use Axitrace\OpenCart\Core\Normalizer\PlatformInfo;
use Axitrace\OpenCart\Core\Purchase\OrderData;
use Axitrace\OpenCart\Tests\Support\FixedClock;
use Axitrace\OpenCart\Tests\Support\OrderRows;
use Axitrace\OpenCart\Tests\Support\SpyLogger;
use PHPUnit\Framework\TestCase;

/**
 * The order value contract AxiTrace restores the value of an order from
 * (tests/fixtures/order-value-cases.json, a byte-for-byte copy of contracts/order-value-cases.json
 * in the AxiTrace repository; never edit the copy). The server and the browser purchase must carry
 * exactly the amounts of the contract for every OpenCart case and value basis, from the rows of
 * both OpenCart generations.
 *
 * @covers \Axitrace\OpenCart\Core\Normalizer\OrderEventNormalizer
 * @covers \Axitrace\OpenCart\Core\Normalizer\OrderAmounts
 */
final class OrderValueContractTest extends TestCase
{
    /**
     * @return array<string, array{int, array<string, mixed>, string, array<string, mixed>, float}>
     */
    public function cases(): array
    {
        $contract = json_decode((string) file_get_contents(__DIR__ . '/../../fixtures/order-value-cases.json'), true, 512, JSON_THROW_ON_ERROR);
        $cases = [];
        foreach ($contract['cases'] as $case) {
            if ($case['source'] !== OrderEventNormalizer::SOURCE) {
                continue;
            }
            foreach ($case['payloads'] as $basis => $payload) {
                foreach (OrderRows::GENERATIONS as $generation) {
                    $cases[sprintf('%s %s OpenCart %d', $case['id'], $basis, $generation)] = [$generation, $case['order'], $basis, $payload['explicit']['data'], $contract['tolerance']['explicit']];
                }
            }
        }

        return $cases;
    }

    public function testEveryCaseCoversEveryValueBasis(): void
    {
        $bases = [];
        foreach ($this->cases() as [, , $basis]) {
            $bases[$basis] = ($bases[$basis] ?? 0) + 1;
        }

        self::assertSame(ConversionValueBasis::ALL_BASES, array_keys($bases));
        self::assertCount(1, array_unique($bases));
    }

    /**
     * @dataProvider cases
     *
     * @param array<string, mixed> $facts
     * @param array<string, mixed> $expected
     */
    public function testServerAndBrowserPurchaseCarryTheContractValues(int $generation, array $facts, string $basis, array $expected, float $tolerance): void
    {
        $normalizer = new OrderEventNormalizer(new PlatformInfo('1.2.0', '4.1.0.4', '8.3.37'), new FixedClock(), new UnitCostResolver(), new SpyLogger());
        $order = self::order($generation, $facts);

        $server = $normalizer->normalize($order, 'event', 'pk', $basis, null, 'status', 2);
        self::assertSame('opencart', $server['source']);
        self::assertContract($expected, $server['data'], $tolerance, 'server');
        self::assertContract($expected, $normalizer->browserPurchase($order, 'event', $basis, null), $tolerance, 'browser');
    }

    /**
     * @param array<int|string, mixed> $expected
     * @param array<int|string, mixed> $actual
     */
    private static function assertContract(array $expected, array $actual, float $tolerance, string $path): void
    {
        foreach ($expected as $key => $value) {
            $label = $path . '.' . $key;
            self::assertArrayHasKey($key, $actual, $label);
            if (is_array($value)) {
                self::assertIsArray($actual[$key], $label);
                if ($key === 'products') {
                    self::assertCount(count($value), $actual[$key], $label);
                }
                self::assertContract($value, $actual[$key], $tolerance, $label);
            } elseif (is_int($value) || is_float($value)) {
                self::assertIsFloat($actual[$key], $label);
                self::assertEqualsWithDelta($value, $actual[$key], $tolerance, $label);
            } else {
                self::assertSame($value, $actual[$key], $label);
            }
        }
    }

    /**
     * The order as OpenCart stores it: net prices with the tax per unit, a net shipping row, a
     * discount as a negative coupon row and one tax row for everything.
     *
     * @param array<string, mixed> $facts
     */
    private static function order(int $generation, array $facts): OrderData
    {
        $lines = [];
        foreach ($facts['lines'] as $line) {
            $lines[] = [$line['quantity'], (float) $line['unitPriceNet'], $line['unitPriceGross'] - $line['unitPriceNet']];
        }
        $totals = [['shipping', (float) $facts['shippingNet']]];
        foreach ($facts['otherLines'] as $other) {
            self::assertSame('discount', $other['type'], 'the only line without a product an OpenCart case has');
            $totals[] = ['coupon', (float) $other['net']];
        }
        $totals[] = ['tax', (float) $facts['taxTotal']];

        return OrderRows::map($generation, $facts['currency'], (float) $facts['grossTotal'], $lines, $totals);
    }
}
