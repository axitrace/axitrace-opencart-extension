<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Unit\Purchase;

use Axitrace\OpenCart\Core\Config\ExtensionConfig;
use Axitrace\OpenCart\Core\EventId\Ga4TransactionEventId;
use Axitrace\OpenCart\Tests\Support\FakeRequest;
use Axitrace\OpenCart\Tests\Support\OcFixtures;
use Axitrace\OpenCart\Tests\Support\Pipeline;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Axitrace\OpenCart\Core\Purchase\BrowserPurchase
 * @covers \Axitrace\OpenCart\Core\Purchase\PurchaseStatuses
 */
final class BrowserPurchaseTest extends TestCase
{
    public function testTheSuccessPageCarriesTheServerEventId(): void
    {
        $p = (new Pipeline())->enable();
        $p->orders->add(OcFixtures::order('3.0.3.8', 'f-two-option-values'));
        $p->snapshots->onOrderAdded(3, 0, new FakeRequest(), [['productId' => 42, 'optionValueIds' => [40, 31]]]);

        $item = $p->browserPurchase->forOrder(3);

        self::assertNotNull($item);
        self::assertSame('transaction.charge', $item['event']);
        self::assertSame(Ga4TransactionEventId::fromTransaction(Pipeline::PK, '3'), $item['eventSalt']);
        self::assertSame($item['eventSalt'], $item['data']['eventSalt']);
        self::assertSame('31-40', $item['data']['products'][0]['variantId']);
        self::assertArrayNotHasKey('unitCost', $item['data']['products'][0]);
    }

    public function testTheSuccessPageCarriesTheOrderValueFieldsOfTheServerPurchase(): void
    {
        foreach (['3.0.3.8' => 283.2, '4.1.0.4' => 305.2] as $tag => $orderTotal) {
            $p = (new Pipeline())->enable(0, Pipeline::PK, Pipeline::SK, [ExtensionConfig::VALUE_BASIS => 'net_excl_shipping']);
            $p->orders->add(OcFixtures::order($tag, 'f-two-option-values'));

            $data = $p->browserPurchase->forOrder(3)['data'] ?? [];

            self::assertSame('net_excl_shipping', $data['valueBasis'] ?? null, $tag);
            self::assertSame($orderTotal, $data['grossTotal'] ?? null, $tag);
            self::assertSame(5.0, $data['shippingNet'] ?? null, $tag);
            self::assertSame('net', $data['linePriceBasis'] ?? null, $tag);
            self::assertFalse($data['taxesIncluded'] ?? null, $tag);
        }
    }

    public function testNoBrowserPurchaseForAnOrderThatIsNotASaleYet(): void
    {
        $p = (new Pipeline())->enable(0, Pipeline::PK, Pipeline::SK, [ExtensionConfig::PURCHASE_STATUSES => '2']);
        $p->orders->add(OcFixtures::order('3.0.3.8', 'b1-bank-transfer-order'));

        self::assertNull($p->browserPurchase->forOrder(2));
        self::assertNull($p->browserPurchase->forOrder(404));
    }

    public function testNoBrowserPurchaseForAnExcludedCustomer(): void
    {
        $p = (new Pipeline())->enable(0, Pipeline::PK, Pipeline::SK, [ExtensionConfig::EXCLUDED_CUSTOMER_GROUPS => '1']);
        $p->orders->add(OcFixtures::order('3.0.3.8', 'a-cod-order'));

        self::assertNull($p->browserPurchase->forOrder(1));
    }

    public function testLiveStatusesOfAStoreWithoutItsOwnFallBackToTheDefaultStore(): void
    {
        $p = (new Pipeline())->enable(2);
        $statuses = new \Axitrace\OpenCart\Core\Purchase\PurchaseStatuses($p->config, $p->settings);

        self::assertSame([5, 1, 2, 3], $statuses->purchase(2));
        $p->settings->core[0]['config_processing_status'] = '["2"]';
        self::assertSame([2, 5, 3], $statuses->purchase(2));
    }
}
