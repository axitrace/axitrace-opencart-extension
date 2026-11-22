<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Unit\Purchase;

use Axitrace\OpenCart\Core\Adapter\HttpResponse;
use Axitrace\OpenCart\Core\Config\ExtensionConfig;
use Axitrace\OpenCart\Core\EventId\Ga4TransactionEventId;
use Axitrace\OpenCart\Core\Purchase\PurchaseLedger;
use Axitrace\OpenCart\Core\Purchase\PurchaseSender;
use Axitrace\OpenCart\Core\Purchase\PurchaseService;
use Axitrace\OpenCart\Tests\Support\FakeRequest;
use Axitrace\OpenCart\Tests\Support\OcFixtures;
use Axitrace\OpenCart\Tests\Support\Pipeline;
use PHPUnit\Framework\TestCase;

/**
 * The order history event end to end on SQLite, over the captured orders.
 *
 * @covers \Axitrace\OpenCart\Core\Purchase\PurchaseService
 * @covers \Axitrace\OpenCart\Core\Purchase\PurchaseLedger
 * @covers \Axitrace\OpenCart\Core\Purchase\PurchaseSender
 * @covers \Axitrace\OpenCart\Core\Purchase\OrderRowRepository
 * @covers \Axitrace\OpenCart\Core\Snapshot\SnapshotWriter
 */
final class PurchaseServiceTest extends TestCase
{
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
    public function testCodOrderIsSentOnceAtPlacement(string $tag): void
    {
        $p = (new Pipeline(strpos($tag, '4.') === 0))->enable();
        $p->orders->add(OcFixtures::order($tag, 'a-cod-order'));
        $p->snapshots->onOrderAdded(1, 0, new FakeRequest(['vt_vid' => 'vid_12345678', '_fbp' => 'fb.1.1700000000000.42'], ['gclid' => 'G1']));

        $p->purchases->onHistory(1, 1);
        $p->purchases->onHistory(1, 1);
        $p->purchases->onHistory(1, 5);

        self::assertSame(['https://stat.axitrace.com/v1/plugin/pixel'], $p->http->urls(), 'one request whatever the number of history events');
        $body = $p->http->body(0);
        self::assertSame(Ga4TransactionEventId::fromTransaction(Pipeline::PK, '1'), $body['eventSalt']);
        self::assertSame('vid_12345678', $body['userId']);
        self::assertSame('G1', $body['data']['gclid']);
        self::assertSame('status', $body['data']['trigger'], 'Pending is a purchase status with the defaults (D8)');
        self::assertStringStartsWith('Basic ', $p->http->requests[0]['headers']['Authorization']);
        self::assertTrue(PurchaseLedger::isSent($p->row(1)));
    }

    /**
     * @dataProvider fullTier
     */
    public function testBankTransferWithPendingUntickedWaitsForProcessing(string $tag): void
    {
        $p = (new Pipeline())->enable(0, Pipeline::PK, Pipeline::SK, [ExtensionConfig::PURCHASE_STATUSES => '2,3,5']);
        $p->orders->add(OcFixtures::order($tag, 'b1-bank-transfer-order'));
        $p->snapshots->onOrderAdded(2, 0, new FakeRequest());

        $p->purchases->onHistory(2, 1);
        self::assertSame([], $p->http->requests);

        $p->orders->add(OcFixtures::order($tag, 'b2-admin-status-processing'));
        $p->purchases->onHistory(2, 2);
        $p->purchases->onHistory(2, 2);

        self::assertCount(1, $p->http->requests, 'Processing twice: the claim is the only dedup (T1 item 6 c)');
        self::assertSame('203.0.113.7', $p->http->body(0)['ip'], 'the buyer IP from the snapshot, not the admin request');
    }

    public function testWithoutSnapshotTheOrderRowsOwnIpAndAgentAreUsed(): void
    {
        $p = (new Pipeline())->enable();
        $p->orders->add(OcFixtures::order('3.0.3.8', 'a-cod-order'));

        $p->purchases->onHistory(1, 1);

        self::assertSame('172.18.0.1', $p->http->body(0)['ip']);
        self::assertStringContainsString('Chrome', (string) $p->http->body(0)['userAgent']);
    }

    public function testAnUndeliveredPurchaseIsQueuedWithTheSameEventIdAndKeepsItsClaim(): void
    {
        $p = (new Pipeline())->enable();
        $p->http->willAnswer(HttpResponse::transportError('timeout'));
        $p->orders->add(OcFixtures::order('3.0.3.8', 'a-cod-order'));

        $p->purchases->onHistory(1, 1);
        $p->purchases->onHistory(1, 5);

        $queued = $p->queueRows();
        self::assertCount(1, $queued);
        self::assertSame(Ga4TransactionEventId::fromTransaction(Pipeline::PK, '1'), $queued[0]['event_id']);
        self::assertSame('queued', $queued[0]['status']);
        self::assertStringNotContainsString(Pipeline::SK, (string) $queued[0]['payload']);
        self::assertTrue(PurchaseLedger::isClaimed($p->row(1)));
        self::assertFalse(PurchaseLedger::isSent($p->row(1)));
        self::assertCount(1, $p->http->requests, 'a later status change does not send again: the queue does');
        self::assertSame(PurchaseSender::FAILURE_DELIVERY, $p->failures->all(0)[0]['code']);
    }

    public function testARefusedPurchaseIsRecordedDead(): void
    {
        $p = (new Pipeline())->enable();
        $p->http->willAnswer(new HttpResponse(400, [], 'eventSalt required'));
        $p->orders->add(OcFixtures::order('3.0.3.8', 'a-cod-order'));

        $p->purchases->onHistory(1, 1);

        self::assertSame('dead', $p->queueRows()[0]['status']);
        self::assertStringContainsString('eventSalt required', (string) $p->queueRows()[0]['last_error']);
    }

    public function testExcludedCustomerGroupIsVoided(): void
    {
        $p = (new Pipeline())->enable(0, Pipeline::PK, Pipeline::SK, [ExtensionConfig::EXCLUDED_CUSTOMER_GROUPS => '1']);
        $p->orders->add(OcFixtures::order('4.1.0.4', 'a-cod-order'));

        $p->purchases->onHistory(1, 1);

        self::assertSame([], $p->http->requests);
        self::assertTrue(PurchaseLedger::isVoid($p->row(1)));
    }

    public function testConsentModeAllWithoutConsentIsVoided(): void
    {
        $p = (new Pipeline(true))->enable(0, Pipeline::PK, Pipeline::SK, [ExtensionConfig::CONSENT_MODE => 'all']);
        $p->orders->add(OcFixtures::order('4.1.0.4', 'a-cod-order'));
        $p->snapshots->onOrderAdded(1, 0, new FakeRequest(['policy' => '0']));

        $p->purchases->onHistory(1, 1);

        self::assertSame([], $p->http->requests);
        self::assertTrue(PurchaseLedger::isVoid($p->row(1)));
    }

    public function testConsentModeAllWithTheOpenCart4PolicyCookieIsSent(): void
    {
        $p = (new Pipeline(true))->enable(0, Pipeline::PK, Pipeline::SK, [ExtensionConfig::CONSENT_MODE => 'all']);
        $p->orders->add(OcFixtures::order('4.1.0.4', 'a-cod-order'));
        $p->snapshots->onOrderAdded(1, 0, new FakeRequest(['policy' => '1']));

        $p->purchases->onHistory(1, 1);

        self::assertCount(1, $p->http->requests);
        self::assertSame('granted', $p->http->body(0)['data']['consent']);
    }

    public function testDisabledStoreSendsNothing(): void
    {
        $p = new Pipeline();
        $p->orders->add(OcFixtures::order('3.0.3.8', 'a-cod-order'));

        $p->purchases->onHistory(1, 1);

        self::assertSame([], $p->http->requests);
        self::assertNull($p->rows->find(1));
    }

    public function testWithoutASecretKeyTheCostsAreStripped(): void
    {
        $p = (new Pipeline())->enable(0, Pipeline::PK, '');
        $p->costs->save(40, 10.0, []);
        $p->orders->add(OcFixtures::order('3.0.3.8', 'a-cod-order'));

        $p->purchases->onHistory(1, 1);

        self::assertArrayNotHasKey('Authorization', $p->http->requests[0]['headers']);
        self::assertArrayNotHasKey('unitCost', $p->http->body(0)['data']['products'][0]);
    }

    public function testWithASecretKeyTheCostIsSent(): void
    {
        $p = (new Pipeline())->enable();
        $p->costs->save(42, 12.5, [40 => 2.0]);
        $p->orders->add(OcFixtures::order('4.1.0.4', 'f-two-option-values'));

        $p->purchases->onHistory(3, 1);

        self::assertSame(['amount' => 14.5, 'currency' => 'USD'], $p->http->body(0)['data']['products'][0]['unitCost']);
    }

    public function testARejectedSecretKeyIsResentOnceWithoutKeyAndCosts(): void
    {
        $p = (new Pipeline())->enable();
        $p->costs->save(42, 12.5, []);
        $p->http->willAnswer(new HttpResponse(401), new HttpResponse(200));
        $p->orders->add(OcFixtures::order('4.1.0.4', 'f-two-option-values'));

        $p->purchases->onHistory(3, 1);

        self::assertCount(2, $p->http->requests);
        self::assertArrayNotHasKey('Authorization', $p->http->requests[1]['headers']);
        self::assertArrayNotHasKey('unitCost', $p->http->body(1)['data']['products'][0]);
        self::assertTrue(PurchaseLedger::isSent($p->row(3)));
        self::assertSame(PurchaseSender::FAILURE_SECRET_KEY_REJECTED, $p->failures->all(0)[0]['code']);
    }

    public function testMultistoreUsesTheOrdersStoreKeyAndDomain(): void
    {
        $p = (new Pipeline())->enable(0)->enable(1, Pipeline::PK_2, Pipeline::SK_2, [ExtensionConfig::TRACKING_DOMAIN => 'track.store-two.com']);
        $order = OcFixtures::order('3.0.3.8', 'a-cod-order');
        $p->orders->add(new \Axitrace\OpenCart\Core\Purchase\OrderData(
            7, 1, 1, 'USD', 1.0, $order->total(), $order->taxTotal(), $order->shippingTotal(), 'cod', 1, $order->dateAdded(), 'UTC', $order->customer(), $order->lines()
        ));

        $p->purchases->onHistory(7, 1);

        self::assertSame('https://track.store-two.com/v1/plugin/pixel', $p->http->requests[0]['url']);
        self::assertSame(Pipeline::PK_2, $p->http->body(0)['workspace_public_key']);
        self::assertSame('Basic ' . base64_encode(Pipeline::SK_2 . ':'), $p->http->requests[0]['headers']['Authorization']);
        self::assertSame(Ga4TransactionEventId::fromTransaction(Pipeline::PK_2, '7'), $p->http->body(0)['eventSalt']);
    }

    public function testAThrowingReaderNeverPropagates(): void
    {
        $p = (new Pipeline())->enable();
        $p->orders->throw = true;

        $p->purchases->onHistory(1, 1);
        $p->snapshots->onOrderAdded(1, 0, new FakeRequest());

        self::assertSame(PurchaseService::FAILURE_CODE, $p->failures->all(0)[0]['code']);
        self::assertStringContainsString('RuntimeException: code 1062, database gone', $p->failures->all(0)[0]['message']);
    }

    public function testADatabaseErrorNeverPutsTheSqlOrBuyerDataIntoTheLogOrTheAdminPage(): void
    {
        $p = (new Pipeline())->enable();
        $p->orders->throw = true;
        $p->orders->throwMessage = "Error: Duplicate entry 'ada.tester@example.com' for key 'email'<br />Error No: 1062<br />INSERT INTO `oc_axitrace_failed_event` SET payload = '{\"email\":\"ada.tester@example.com\",\"phone\":\"+44 20 7946 0000\"}'";

        $p->purchases->onHistory(1, 1);
        $p->snapshots->onOrderAdded(1, 0, new FakeRequest());

        $recorded = json_encode($p->failures->all(0)) . json_encode($p->logger->lines);
        self::assertStringNotContainsString('ada.tester@example.com', (string) $recorded);
        self::assertStringNotContainsString('7946', (string) $recorded);
        self::assertStringNotContainsString('INSERT', (string) $recorded);
        self::assertStringContainsString('code 1062, Error: Duplicate entry ? for key ?', $p->failures->all(0)[0]['message']);
    }

    public function testAQueueWriteFailureKeepsTheSqlOutOfTheRecord(): void
    {
        $p = (new Pipeline())->enable();
        $p->http->willAnswer(\Axitrace\OpenCart\Core\Adapter\HttpResponse::transportError('timeout'));
        $p->orders->add(OcFixtures::order('3.0.3.8', 'a-cod-order'));
        $p->db->failOn = 'oc_axitrace_failed_event';

        $p->purchases->onHistory(1, 1);

        $failure = $p->failures->all(0)[0];
        self::assertSame(PurchaseSender::FAILURE_QUEUE_WRITE, $failure['code']);
        self::assertStringNotContainsString('ada.tester@example.com', $failure['message']);
        self::assertStringNotContainsString('INSERT', $failure['message']);
        self::assertFalse(PurchaseLedger::isClaimed($p->row(1)), 'neither delivered nor queued: the claim is given back');
    }

    public function testRefundedAfterSendReportsAFullRefund(): void
    {
        $p = (new Pipeline())->enable();
        $p->orders->add(OcFixtures::order('3.0.3.8', 'a-cod-order'));
        $p->purchases->onHistory(1, 1);

        $p->purchases->onHistory(1, 11);
        $p->purchases->onHistory(1, 11);
        $p->purchases->onHistory(1, 13);

        self::assertSame(['https://stat.axitrace.com/v1/plugin/pixel', 'https://stat.axitrace.com/v1/refund'], $p->http->urls());
        $refund = $p->http->body(1);
        self::assertSame('opencart:1:state:11', $refund['refundId']);
        self::assertSame(131.2, $refund['amount']);
        self::assertFalse($refund['isCancellation']);
        self::assertSame(Pipeline::PK, $refund['workspace_public_key']);
        self::assertSame('refunded', $p->row(1)['refund_state']);
    }

    public function testRefundedBeforeSendIsVoidAndNeverRefunded(): void
    {
        $p = (new Pipeline())->enable(0, Pipeline::PK, Pipeline::SK, [ExtensionConfig::PURCHASE_STATUSES => '2']);
        $p->orders->add(OcFixtures::order('3.0.3.8', 'b1-bank-transfer-order'));
        $p->snapshots->onOrderAdded(2, 0, new FakeRequest());

        $p->purchases->onHistory(2, 7);

        self::assertSame([], $p->http->requests);
        self::assertTrue(PurchaseLedger::isVoid($p->row(2)));

        $p->purchases->onHistory(2, 2);
        self::assertCount(1, $p->http->requests, 'a revived and paid order is still a sale');
    }
}
