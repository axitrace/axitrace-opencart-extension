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

        $failure = $p->failures->allWithGlobal(0)[0];
        self::assertSame(PurchaseService::FAILURE_CODE, $failure['code']);
        self::assertStringContainsString('RuntimeException: code 1062, database gone', $failure['message']);
        self::assertSame([], $p->failures->all(0), 'the order could not be read: its store is unknown, so the record is shop-wide');
    }

    public function testADatabaseErrorNeverPutsTheSqlOrBuyerDataIntoTheLogOrTheAdminPage(): void
    {
        $p = (new Pipeline())->enable();
        $p->orders->throw = true;
        $p->orders->throwMessage = "Error: Duplicate entry 'ada.tester@example.com' for key 'email'<br />Error No: 1062<br />INSERT INTO `oc_axitrace_failed_event` SET payload = '{\"email\":\"ada.tester@example.com\",\"phone\":\"+44 20 7946 0000\"}'";

        $p->purchases->onHistory(1, 1);
        $p->snapshots->onOrderAdded(1, 0, new FakeRequest());

        $recorded = json_encode($p->failures->allWithGlobal(0)) . json_encode($p->logger->lines);
        self::assertStringNotContainsString('ada.tester@example.com', (string) $recorded);
        self::assertStringNotContainsString('7946', (string) $recorded);
        self::assertStringNotContainsString('INSERT', (string) $recorded);
        self::assertStringContainsString('code 1062, Error: Duplicate entry ? for key ?', $p->failures->allWithGlobal(0)[0]['message']);
    }

    public function testAQueueWriteFailureKeepsTheSqlOutOfTheRecord(): void
    {
        $p = (new Pipeline())->enable();
        $p->http->willAnswer(\Axitrace\OpenCart\Core\Adapter\HttpResponse::transportError('timeout'));
        $p->orders->add(OcFixtures::order('3.0.3.8', 'a-cod-order'));
        $p->db->failOn = 'INSERT INTO `oc_axitrace_failed_event`';

        $p->purchases->onHistory(1, 1);

        $failure = $p->failures->all(0)[0];
        self::assertSame(PurchaseSender::FAILURE_QUEUE_WRITE, $failure['code']);
        self::assertStringNotContainsString('ada.tester@example.com', $failure['message']);
        self::assertStringNotContainsString('INSERT', $failure['message']);
        self::assertSame(['1'], $failure['subjects']);
        self::assertTrue(PurchaseLedger::isClaimed($p->row(1)), 'the claim stays with its pending payload');
        self::assertNotNull($p->row(1)['pending_payload']);

        // The next retry run, once the claim is stale, queues it again with the same eventSalt.
        $p->db->failOn = '';
        $p->clock->advance(16 * 60);
        $p->runner->run(1, 1.5);
        $queued = $p->queueRows();
        self::assertCount(1, $queued);
        self::assertSame($p->http->body(0)['eventSalt'], $queued[0]['event_id']);
        self::assertSame('stale_claim_recovered', $p->failures->allWithGlobal(0)[0]['code']);
    }

    public function testAStaleClaimWithoutPayloadIsReleasedForTheNextStatusChange(): void
    {
        $p = (new Pipeline())->enable();
        $p->orders->add(OcFixtures::order('3.0.3.8', 'a-cod-order'));
        $p->snapshots->onOrderAdded(1, 0, new FakeRequest());
        $p->ledger->claim(1, 'status', $p->clock->now());

        $p->clock->advance(16 * 60);
        self::assertSame(1, $p->runner->sweepStaleClaims($p->clock->now()));

        self::assertFalse(PurchaseLedger::isClaimed($p->row(1)));
        $p->purchases->onHistory(1, 5);
        self::assertCount(1, $p->http->requests);
    }

    public function testAnotherOrdersSuccessNeverClearsADeliveryFailure(): void
    {
        $p = (new Pipeline())->enable();
        $p->http->willAnswer(HttpResponse::transportError('timeout'), new HttpResponse(200));
        $p->orders->add(OcFixtures::order('3.0.3.8', 'a-cod-order'));
        $p->orders->add(OcFixtures::order('3.0.3.8', 'b1-bank-transfer-order'));

        $p->purchases->onHistory(1, 1);
        $p->purchases->onHistory(2, 1);

        $failures = array_column($p->failures->all(0), null, 'code');
        self::assertArrayHasKey(PurchaseSender::FAILURE_DELIVERY, $failures, 'order 2 was delivered; order 1 still was not');
        self::assertSame(['1'], $failures[PurchaseSender::FAILURE_DELIVERY]['subjects']);

        $p->clock->advance(301);
        $p->runner->run(5, 1.5);
        self::assertSame([], $p->failures->all(0), 'order 1 delivered by the retry: its failure goes');
    }

    public function testAnUnusableCurrencyValueIsNeverSentAsZero(): void
    {
        $p = (new Pipeline())->enable();
        $order = OcFixtures::order('3.0.3.8', 'a-cod-order');
        $p->orders->add(new \Axitrace\OpenCart\Core\Purchase\OrderData(1, 0, 1, 'USD', 0.0, $order->total(), $order->taxTotal(), $order->shippingTotal(), 'cod', 1, $order->dateAdded(), 'UTC', $order->customer(), $order->lines()));

        $p->purchases->onHistory(1, 1);

        self::assertSame([], $p->http->requests);
        self::assertFalse(PurchaseLedger::isClaimed($p->row(1)), 'nothing left the shop: the claim is given back');
        self::assertStringContainsString('currency_value is not a positive number', $p->failures->all(0)[0]['message']);
    }

    public function testAFailedClaimReleaseKeepsTheOriginalError(): void
    {
        $p = (new Pipeline())->enable();
        $order = OcFixtures::order('3.0.3.8', 'a-cod-order');
        $p->orders->add(new \Axitrace\OpenCart\Core\Purchase\OrderData(1, 0, 1, 'USD', 0.0, $order->total(), $order->taxTotal(), $order->shippingTotal(), 'cod', 1, $order->dateAdded(), 'UTC', $order->customer(), $order->lines()));
        $p->db->failOn = 'SET `purchase_claimed_at` = NULL';

        $p->purchases->onHistory(1, 1);

        $messages = implode("\n", array_column($p->failures->all(0), 'message'));
        self::assertStringContainsString('giving its claim back failed too', $messages);
        self::assertStringContainsString('currency_value is not a positive number', $messages);
    }

    public function testAFailedSentMarkAfterADeliveryIsSaidPlainly(): void
    {
        $p = (new Pipeline())->enable();
        $p->orders->add(OcFixtures::order('3.0.3.8', 'a-cod-order'));
        $p->db->failOn = 'SET `purchase_sent_at`';

        $p->purchases->onHistory(1, 1);

        self::assertCount(1, $p->http->requests);
        self::assertSame(PurchaseService::FAILURE_DELIVERED_STATE, $p->failures->all(0)[0]['code']);
        self::assertStringContainsString('WAS delivered', $p->failures->all(0)[0]['message']);
    }

    public function testARefusalWhoseMarkerFailsIsNotReportedAsAQueueFailure(): void
    {
        $p = (new Pipeline())->enable();
        $p->http->willAnswer(new HttpResponse(400, [], 'refused'));
        $p->orders->add(OcFixtures::order('3.0.3.8', 'a-cod-order'));
        $p->db->failOn = 'SET `purchase_failed_at`';

        $p->purchases->onHistory(1, 1);

        $codes = array_column($p->failures->all(0), 'code');
        self::assertContains(\Axitrace\OpenCart\Core\Retry\RetryRunner::FAILURE_MARKER, $codes);
        self::assertNotContains(PurchaseSender::FAILURE_QUEUE_WRITE, $codes);
        self::assertSame('dead', $p->queueRows()[0]['status'], 'the dead row is still written');
        self::assertNull($p->queue->dueAt(), 'no sweep wake-up for a refused purchase');
    }

    public function testTheSweepIsWokenEvenWhenTheDeliveredMarkFailsToo(): void
    {
        $p = (new Pipeline())->enable();
        $p->orders->add(OcFixtures::order('3.0.3.8', 'a-cod-order'));
        $p->db->failOnAny = ['SET `purchase_sent_at`', "SET `pending_payload` = 'delivered'"];

        $p->purchases->onHistory(1, 1);

        self::assertSame($p->clock->now()->getTimestamp() + \Axitrace\OpenCart\Core\Retry\RetryRunner::STALE_CLAIM_MINUTES * 60, $p->queue->dueAt());
    }

    public function testConsentModeAllWithoutAnySnapshotIsRecordedNotJustLogged(): void
    {
        $p = (new Pipeline(true))->enable(0, Pipeline::PK, Pipeline::SK, [ExtensionConfig::CONSENT_MODE => 'all']);
        $p->orders->add(OcFixtures::order('4.1.0.4', 'a-cod-order'));

        $p->purchases->onHistory(1, 1);

        self::assertSame([], $p->http->requests);
        self::assertSame(PurchaseService::FAILURE_SNAPSHOT_MISSING, $p->failures->all(0)[0]['code']);
    }

    public function testACorruptSnapshotIsRecordedAndLogged(): void
    {
        $p = (new Pipeline())->enable();
        $p->orders->add(OcFixtures::order('3.0.3.8', 'a-cod-order'));
        $p->rows->insertNew(1, 0, 'evt', null, $p->clock->now());
        $p->db->pdo->exec("UPDATE oc_axitrace_order SET snapshot = '{broken' WHERE order_id = 1");

        $p->purchases->onHistory(1, 1);

        self::assertSame(PurchaseService::FAILURE_SNAPSHOT_UNREADABLE, $p->failures->all(0)[0]['code']);
        self::assertStringContainsString('not a JSON object', implode("\n", $p->logger->messages('error')));
    }

    public function testTheSnapshotFailureMessageSaysWhatHappensInModeAll(): void
    {
        $p = (new Pipeline(true))->enable(0, Pipeline::PK, Pipeline::SK, [ExtensionConfig::CONSENT_MODE => 'all']);
        $p->db->failOn = 'INSERT IGNORE INTO `oc_axitrace_order`';

        $p->snapshots->onOrderAdded(1, 0, new FakeRequest());

        self::assertStringContainsString('its purchase is NOT sent', $p->failures->all(0)[0]['message']);
    }

    public function testAnUnusableOrderDateIsLogged(): void
    {
        $p = (new Pipeline())->enable();
        $order = OcFixtures::order('3.0.3.8', 'a-cod-order');
        $p->orders->add(new \Axitrace\OpenCart\Core\Purchase\OrderData(1, 0, 1, 'USD', 1.0, $order->total(), $order->taxTotal(), $order->shippingTotal(), 'cod', 1, '0000-00-00 00:00:00', 'UTC', $order->customer(), $order->lines()));

        $p->purchases->onHistory(1, 1);

        self::assertStringContainsString('order 1: its date_added', implode("\n", $p->logger->messages('warning')));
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
