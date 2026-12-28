<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Unit\Normalizer;

use Axitrace\OpenCart\Core\Cost\UnitCostResolver;
use Axitrace\OpenCart\Core\Normalizer\ConversionValueBasis;
use Axitrace\OpenCart\Core\Normalizer\OrderAmounts;
use Axitrace\OpenCart\Core\Normalizer\OrderEventNormalizer;
use Axitrace\OpenCart\Core\Normalizer\PlatformInfo;
use Axitrace\OpenCart\Core\Purchase\OrderCustomer;
use Axitrace\OpenCart\Core\Purchase\OrderData;
use Axitrace\OpenCart\Core\Purchase\OrderLine;
use Axitrace\OpenCart\Tests\Support\FixedClock;
use Axitrace\OpenCart\Tests\Support\OcFixtures;
use Axitrace\OpenCart\Tests\Support\OrderRows;
use Axitrace\OpenCart\Tests\Support\SpyLogger;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Axitrace\OpenCart\Core\Normalizer\OrderEventNormalizer
 * @covers \Axitrace\OpenCart\Core\Normalizer\OrderAmounts
 */
final class OrderEventNormalizerTest extends TestCase
{
    private const PK = 'pk_live_0123456789abcdef0123456789abcdef';
    private const EVENT_ID = '2430b75b-79f6-5b8a-b1c4-5057ff678cac';

    /** The extras the OpenCart purchase adds to the Shopware key set (A26). */
    private const OPENCART_DATA_EXTRAS = ['ocVersion', 'phpVersion', 'trigger', 'orderStatusId'];
    private const OPENCART_PRODUCT_EXTRAS = ['variantId'];

    /**
     * @return array<string, array{required: list<string>, all: list<string>}>
     */
    private static function shopwareKeys(): array
    {
        $sections = [];
        foreach ((array) file(__DIR__ . '/../../fixtures/shopware_payload_keys.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $line = (string) $line;
            if (strpos($line, '#') === 0) {
                continue;
            }
            $parts = preg_split('/\s+/', trim($line)) ?: [];
            $section = (string) $parts[0];
            $sections[$section] = $sections[$section] ?? ['required' => [], 'all' => []];
            $sections[$section]['all'][] = (string) $parts[1];
            if (($parts[2] ?? '') !== 'optional') {
                $sections[$section]['required'][] = (string) $parts[1];
            }
        }

        return $sections;
    }

    /**
     * @return array<string, array{string}>
     */
    public function fullTier(): array
    {
        return ['3.0.3.8' => ['3.0.3.8'], '4.1.0.4' => ['4.1.0.4']];
    }

    /**
     * @dataProvider fullTier
     */
    public function testKeysAreTheShopwareKeySetPlusTheOpenCartExtras(string $tag): void
    {
        $shopware = self::shopwareKeys();
        $payload = self::normalizer()->normalize(OcFixtures::order($tag, 'f-two-option-values'), self::EVENT_ID, self::PK, 'gross_total', self::snapshot(), 'cod', 1, [42 => [0 => 10.0]]);

        self::assertSame($shopware['top']['all'], array_keys($payload));
        $data = $payload['data'];
        foreach ($shopware['data']['required'] as $key) {
            self::assertArrayHasKey($key, $data, $key);
        }
        self::assertSame([], array_values(array_diff(array_keys($data), $shopware['data']['all'], self::OPENCART_DATA_EXTRAS)));
        self::assertSame($shopware['client']['all'], array_keys($data['client']));
        foreach ($data['products'] as $product) {
            self::assertSame([], array_values(array_diff(array_keys($product), $shopware['product']['all'], self::OPENCART_PRODUCT_EXTRAS)));
            foreach ($shopware['product']['required'] as $key) {
                self::assertArrayHasKey($key, $product, $key);
            }
        }
    }

    public function testGoldenPayloadOfTheOptionOrder(): void
    {
        $payload = self::normalizer()->normalize(OcFixtures::order('4.1.0.4', 'f-two-option-values', 'Europe/London'), self::EVENT_ID, self::PK, 'gross_total', self::snapshot(), 'status', 1, []);

        self::assertSame('transaction.charge', $payload['event']);
        self::assertSame(self::EVENT_ID, $payload['eventSalt']);
        self::assertSame(self::EVENT_ID, $payload['event_id']);
        self::assertSame('3', $payload['transactionId']);
        self::assertSame('opencart', $payload['source']);
        self::assertSame('opencart-1.0', $payload['sdkVersion']);
        self::assertSame('0.1.0', $payload['pluginVersion']);
        self::assertSame('2026-11-22T18:08:25Z', $payload['timestamp'], 'date_added in Europe/London (GMT in November) as UTC');
        self::assertSame('203.0.113.7', $payload['ip']);
        self::assertSame('vid_12345678', $payload['userId']);
        self::assertSame('GB', $payload['billingCountry']);

        $data = $payload['data'];
        self::assertSame(['amount' => 305.2, 'currency' => 'USD'], $data['value']);
        self::assertSame(54.2, $data['tax']);
        self::assertSame(6.0, $data['shipping'], 'net 5.00 plus its 1.00 tax');
        self::assertSame(['method' => 'cod'], $data['paymentInfo']);
        self::assertSame('Cl1ck', $data['gclid']);
        self::assertSame('granted', $data['consent']);
        self::assertSame('4.1.0.4', $data['ocVersion']);
        self::assertSame('status', $data['trigger']);
        self::assertSame(1, $data['orderStatusId']);

        $product = $data['products'][0];
        self::assertSame('42', $product['productId']);
        self::assertSame('opencart:42', $product['externalId']);
        self::assertSame('31-40', $product['variantId']);
        self::assertSame('Product 15', $product['sku']);
        self::assertSame(2.0, $product['quantity']);
        self::assertSame(149.6, $product['price'], '123 + 26.60 tax per unit');
        self::assertArrayNotHasKey('unitCost', $product);
    }

    public function testAmountsAreMultipliedByTheCurrencyValue(): void
    {
        $order = self::order(1.2, 'EUR');
        $payload = self::normalizer()->normalize($order, self::EVENT_ID, self::PK, 'gross_total', null, 'status', 2, [7 => [0 => 12.5, 40 => 2.0]]);

        self::assertSame(['amount' => 144.0, 'currency' => 'EUR'], $payload['data']['value']);
        self::assertSame(['amount' => 17.4, 'currency' => 'EUR'], $payload['data']['products'][0]['unitCost'], '(12.50 + 2.00) x 1.2');
        self::assertSame(60.0, $payload['data']['products'][0]['price']);
        self::assertSame('', $payload['ip'], 'no snapshot: nothing guessed');
    }

    /**
     * @return array<string, array{string, float}>
     */
    public function bases(): array
    {
        // total 120, tax 20 (products 18, shipping 2), shipping net 10 => gross shipping 12
        return [
            ConversionValueBasis::GROSS_TOTAL => [ConversionValueBasis::GROSS_TOTAL, 120.0],
            ConversionValueBasis::GROSS_EXCL_SHIPPING => [ConversionValueBasis::GROSS_EXCL_SHIPPING, 108.0],
            ConversionValueBasis::NET_TOTAL => [ConversionValueBasis::NET_TOTAL, 100.0],
            ConversionValueBasis::NET_EXCL_SHIPPING => [ConversionValueBasis::NET_EXCL_SHIPPING, 90.0],
        ];
    }

    /**
     * @dataProvider bases
     */
    public function testConversionValueBases(string $basis, float $expected): void
    {
        self::assertSame($expected, OrderAmounts::conversionValue(self::order(1.0, 'USD'), $basis));
    }

    /**
     * Orders of 100.00 net at 8.1% with shipping of 7.31 net (7.90 gross) unless the name says
     * otherwise. OpenCart lowers the tax totals by the tax of a coupon or of reward points.
     *
     * @return array<string, array{float, list<array{int, float, float}>, list<array{string, float}>, float, float}>
     */
    public function discountedOrders(): array
    {
        $line = [[1, 100.0, 8.1]];

        return [
            // tax 8.10 - 0.81 + 0.5921; merchandise 90.00 x 1.081 = 97.29
            'coupon' => [105.1921, $line, [['shipping', 7.31], ['coupon', -10.0], ['tax', 7.8821]], 7.9, 97.29],
            'reward points' => [105.1921, $line, [['reward', -10.0], ['shipping', 7.31], ['tax', 7.8821]], 7.9, 97.29],
            // The coupon row holds the shipping cost too, and the shipping tax is taken off: 8.10 - 0.81.
            'coupon with free shipping' => [97.29, $line, [['shipping', 7.31], ['coupon', -17.31], ['tax', 7.29]], 7.9, 89.39],
            // 100.00 at 20% and 100.00 at 5%, 10% off, shipping 10.00 at 20%: tax 25.00 - 2.50 + 2.00.
            'coupon, mixed rates' => [214.5, [[1, 100.0, 20.0], [2, 50.0, 2.5]], [['shipping', 10.0], ['coupon', -20.0], ['tax', 18.0], ['tax', 6.5]], 12.0, 202.5],
            // A gift voucher and store credit pay the order, its tax stays 8.10 + 0.5921.
            'voucher and credit' => [66.0021, $line, [['shipping', 7.31], ['tax', 8.6921], ['credit', -20.0], ['voucher', -30.0]], 7.9, 58.1],
            // A coupon for the tax-free line only: the tax of the other line is untouched.
            'coupon without shipping' => [170.0, [[1, 100.0, 0.0], [1, 100.0, 20.0]], [['coupon', -50.0], ['tax', 20.0]], 0.0, 170.0],
        ];
    }

    /**
     * @dataProvider discountedOrders
     *
     * @param list<array{int, float, float}> $lines
     * @param list<array{string, float}>     $totals
     */
    public function testADiscountDoesNotLowerTheGrossShipping(float $total, array $lines, array $totals, float $shippingGross, float $grossExclShipping): void
    {
        foreach (OrderRows::GENERATIONS as $generation) {
            $order = OrderRows::map($generation, 'CHF', $total, $lines, $totals);
            $data = self::normalizer()->normalize($order, self::EVENT_ID, self::PK, 'gross_excl_shipping', null, 'status', 2)['data'];

            self::assertSame($shippingGross, $data['shipping'], 'OpenCart ' . $generation);
            self::assertSame($grossExclShipping, $data['value']['amount'], 'OpenCart ' . $generation);
            self::assertSame(round($total, 2), $data['grossTotal'], 'OpenCart ' . $generation);
        }
    }

    public function testBrowserPurchaseNeverCarriesCostsOrTheIp(): void
    {
        $params = self::normalizer()->browserPurchase(self::order(1.0, 'USD'), self::EVENT_ID, 'gross_total', self::snapshot());

        self::assertSame(self::EVENT_ID, $params['eventSalt']);
        self::assertSame('9', $params['orderId']);
        self::assertArrayNotHasKey('ip', $params);
        self::assertArrayNotHasKey('client', $params, 'e-mail, phone and name travel server to server only');
        self::assertStringNotContainsString('a@example.com', (string) json_encode($params));
        self::assertArrayNotHasKey('unitCost', $params['products'][0]);
        self::assertSame(['city' => 'Leeds', 'country' => 'GB', 'state' => '', 'zip' => 'LS1'], $params['shippingAddress']);
    }

    public function testAnInvalidCurrencyIsNeverSent(): void
    {
        $this->expectException(\RuntimeException::class);
        self::normalizer()->normalize(self::order(1.0, 'XX'), self::EVENT_ID, self::PK, 'gross_total', null, 'status', 1);
    }

    public function testAnInvalidTimezoneIsLoggedAndReadAsUtc(): void
    {
        $logger = new SpyLogger();
        $normalizer = new OrderEventNormalizer(new PlatformInfo('0.1.0', '3.0.3.8', '7.4.33'), new FixedClock(), new UnitCostResolver(), $logger);
        $order = new OrderData(1, 0, 1, 'USD', 1.0, 10.0, 0.0, 0.0, 'cod', 1, '2026-11-22 10:00:00', 'Mars/Olympus', new OrderCustomer(), []);

        self::assertSame('2026-11-22T10:00:00Z', $normalizer->timestamp($order));
        self::assertCount(1, $logger->messages('warning'));
    }

    private static function normalizer(): OrderEventNormalizer
    {
        return new OrderEventNormalizer(new PlatformInfo('0.1.0', '4.1.0.4', '8.3.37'), new FixedClock(), new UnitCostResolver(), new SpyLogger());
    }

    private static function order(float $currencyValue, string $currency): OrderData
    {
        // Default currency: 2 x (41 net + 9 tax) = 100 gross; shipping 10 net + 2 tax; total 120, tax 20.
        return new OrderData(
            9,
            0,
            1,
            $currency,
            $currencyValue,
            120.0,
            20.0,
            10.0,
            'cod',
            2,
            '2026-11-22 12:00:00',
            'UTC',
            new OrderCustomer('a@example.com', '+441', 'A', 'B', 'Leeds', 'LS1', 'gb', ''),
            [new OrderLine(1, 7, 'M-7', 'Chair', 2, 41.0, 9.0, [40])]
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function snapshot(): array
    {
        return [
            'clickIds' => ['gclid' => 'Cl1ck', 'unknown' => 'x'],
            'clientIp' => '203.0.113.7',
            'consent' => 'granted',
            'fbp' => 'fb.1.1700000000000.123',
            'userAgent' => 'Mozilla/5.0 Test',
            'visitorId' => 'vid_12345678',
        ];
    }
}
