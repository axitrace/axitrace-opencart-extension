<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Unit\Purchase;

use Axitrace\OpenCart\Core\Purchase\OrderRowMapper;
use Axitrace\OpenCart\Tests\Support\OcFixtures;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Axitrace\OpenCart\Core\Purchase\OrderRowMapper
 * @covers \Axitrace\OpenCart\Core\Purchase\OrderData
 * @covers \Axitrace\OpenCart\Core\Purchase\OrderLine
 * @covers \Axitrace\OpenCart\Core\Purchase\OrderCustomer
 */
final class OrderRowMapperTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public function tags(): array
    {
        $tags = [];
        foreach (OcFixtures::ALL_TAGS as $tag) {
            $tags[$tag] = [$tag];
        }

        return $tags;
    }

    /**
     * @dataProvider tags
     */
    public function testCodOrderOfEveryTag(string $tag): void
    {
        $order = OcFixtures::order($tag, 'a-cod-order');

        self::assertSame(1, $order->orderId());
        self::assertSame(0, $order->storeId());
        self::assertSame(1, $order->customerGroupId());
        self::assertSame('cod', $order->paymentCode());
        self::assertSame('USD', $order->currencyCode());
        self::assertSame(1.0, $order->currencyValue());
        self::assertSame(131.2, $order->total());
        self::assertSame(5.0, $order->shippingTotal());
        self::assertSame(1, $order->orderStatusId());
        self::assertSame('ada.tester@example.com', $order->customer()->email());
        self::assertSame('GB', $order->customer()->countryIso());
        self::assertCount(1, $order->lines());
        self::assertSame('172.18.0.1', $order->ip());
    }

    /**
     * @dataProvider tags
     */
    public function testBankTransferPaymentCode(string $tag): void
    {
        self::assertSame('bank_transfer', OcFixtures::order($tag, 'b1-bank-transfer-order')->paymentCode());
    }

    /**
     * @return array<string, array{string, float, float}>
     */
    public function optionOrders(): array
    {
        return [
            '3.0.3.8' => ['3.0.3.8', 113.0, 52.2],
            '4.1.0.4' => ['4.1.0.4', 123.0, 54.2],
        ];
    }

    /**
     * @dataProvider optionOrders
     */
    public function testOptionValuesAreMappedAndTextOptionsSkipped(string $tag, float $unitPrice, float $tax): void
    {
        $order = OcFixtures::order($tag, 'f-two-option-values');
        $line = $order->lines()[0];

        self::assertSame(42, $line->productId());
        self::assertSame('Product 15', $line->model());
        self::assertSame('Apple Cinema 30"', $line->name(), 'HTML entities of the stored name are decoded');
        self::assertSame(2, $line->quantity());
        self::assertSame($unitPrice, $line->unitPrice());
        self::assertSame([31, 40], $line->optionValueIds(), 'Select=Blue (ov 40) and Radio=Medium (ov 31), sorted; text options have no value id');
        self::assertSame('31-40', $line->variantId());
        self::assertEqualsWithDelta($tax, $order->taxTotal(), 0.0001);
    }

    public function testPaymentCodeOfBothBranches(): void
    {
        self::assertSame('cod', OrderRowMapper::paymentCode(['payment_code' => 'cod', 'payment_method' => 'Cash On Delivery']));
        self::assertSame('cod', OrderRowMapper::paymentCode(['payment_method' => '{"code":"cod.cod","name":"Cash On Delivery"}']));
        self::assertSame('bank_transfer', OrderRowMapper::paymentCode(['payment_method' => ['code' => 'bank_transfer.bank_transfer']]));
        self::assertSame('', OrderRowMapper::paymentCode(['payment_method' => 'Free Checkout']));
    }

    public function testGuestWithoutPaymentAddressUsesTheShippingAddress(): void
    {
        $order = OcFixtures::order('4.1.0.4', 'f-two-option-values');

        self::assertSame('London', $order->customer()->city());
        self::assertSame('SW1A 1AA', $order->customer()->zip());
        self::assertSame('GB', $order->customer()->countryIso());
        self::assertSame('LAN', $order->customer()->zoneCode());
    }

    public function testLineOptionsFromTheAddOrderArguments(): void
    {
        $lines = OrderRowMapper::lineOptionsFromOrderData(['products' => [
            ['product_id' => '42', 'option' => [
                ['product_option_value_id' => '3', 'option_value_id' => '40'],
                ['product_option_value_id' => '0', 'option_value_id' => '0', 'type' => 'text'],
                ['product_option_value_id' => '6', 'option_value_id' => '31'],
            ]],
            ['product_id' => '40', 'option' => []],
        ]]);

        self::assertSame([
            ['productId' => 42, 'optionValueIds' => [40, 31]],
            ['productId' => 40, 'optionValueIds' => []],
        ], $lines);
    }

    public function testCapturedOptionsReplaceTheReadersByPosition(): void
    {
        $order = OcFixtures::order('4.1.0.4', 'f-two-option-values');

        $captured = $order->withCapturedOptions([['productId' => 42, 'optionValueIds' => [99, 12]]]);
        self::assertSame('12-99', $captured->lines()[0]->variantId());
        self::assertSame('31-40', $order->lines()[0]->variantId(), 'the original is unchanged');

        $mismatch = $order->withCapturedOptions([['productId' => 7, 'optionValueIds' => [1]]]);
        self::assertSame('31-40', $mismatch->lines()[0]->variantId(), 'another product at that position is ignored');
    }
}
