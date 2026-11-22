<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Unit\Retry;

use Axitrace\OpenCart\Core\Adapter\HttpResponse;
use Axitrace\OpenCart\Core\Install\StateStore;
use Axitrace\OpenCart\Core\Purchase\PurchaseLedger;
use Axitrace\OpenCart\Core\Retry\CronResponder;
use Axitrace\OpenCart\Core\Retry\FailedEventQueue;
use Axitrace\OpenCart\Core\Retry\RetryLock;
use Axitrace\OpenCart\Core\Retry\RetryRunner;
use Axitrace\OpenCart\Tests\Support\FakeRequest;
use Axitrace\OpenCart\Tests\Support\OcFixtures;
use Axitrace\OpenCart\Tests\Support\Pipeline;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Axitrace\OpenCart\Core\Retry\FailedEventQueue
 * @covers \Axitrace\OpenCart\Core\Retry\RetryRunner
 * @covers \Axitrace\OpenCart\Core\Retry\RetryLock
 * @covers \Axitrace\OpenCart\Core\Retry\LazyTrigger
 * @covers \Axitrace\OpenCart\Core\Retry\CronResponder
 * @covers \Axitrace\OpenCart\Core\Retry\FailedEvent
 * @covers \Axitrace\OpenCart\Core\Retry\RetryReport
 */
final class RetryTest extends TestCase
{
    public function testBackoffSchedule(): void
    {
        $schedule = [];
        for ($n = 1; $n <= 10; ++$n) {
            $schedule[] = FailedEventQueue::backoffSeconds($n);
        }

        self::assertSame([300, 600, 1200, 2400, 4800, 9600, 19200, 21600, 21600, 21600], $schedule);
    }

    public function testAQueuedPurchaseIsDeliveredByTheRunnerAndMarksTheOrderSent(): void
    {
        $p = $this->queuedPurchase();
        self::assertFalse($p->trigger->maybeSchedule(true), 'not due for 5 minutes');

        $p->clock->advance(301);
        self::assertTrue($p->trigger->maybeSchedule(true));
        $p->scheduler->runAll();

        self::assertCount(2, $p->http->requests);
        self::assertSame($p->http->body(0)['eventSalt'], $p->http->body(1)['eventSalt'], 'same event id: AxiTrace deduplicates');
        self::assertSame([], $p->queueRows());
        self::assertTrue(PurchaseLedger::isSent($p->row(1)));
        self::assertNull($p->queue->dueAt());
    }

    public function testStorefrontWithoutFastCgiNeverRunsARetry(): void
    {
        $p = $this->queuedPurchase();
        $p->clock->advance(301);
        $p->scheduler->fpm = false;

        self::assertFalse($p->trigger->maybeSchedule(true));
        self::assertTrue($p->trigger->maybeSchedule(false), 'admin requests run it at shutdown');
    }

    public function testAfterTenAttemptsTheRowIsDead(): void
    {
        $p = $this->queuedPurchase();
        for ($i = 0; $i < 12; ++$i) {
            $p->http->willAnswer(new HttpResponse(503));
            $p->clock->advance(FailedEventQueue::MAX_DELAY_SECONDS + 1);
            $p->trigger->runLocked(RetryRunner::LAZY_BATCH, RetryRunner::LAZY_BUDGET_SECONDS);
        }

        $row = $p->queueRows()[0];
        self::assertSame('dead', $row['status']);
        self::assertSame('10', $row['attempts']);
        self::assertCount(10, $p->http->requests, 'the first attempt plus nine retries');
    }

    public function testTheSecretKeyIsNeverQueuedAndIsReadPerStoreAtEachAttempt(): void
    {
        $p = $this->queuedPurchase();
        self::assertStringNotContainsString('sk_live_', (string) $p->queueRows()[0]['payload']);

        // The merchant replaces the secret key: the retry uses the new one.
        $p->enable(0, Pipeline::PK, Pipeline::SK_2);
        $p->clock->advance(301);
        $p->trigger->runLocked(RetryRunner::LAZY_BATCH, RetryRunner::LAZY_BUDGET_SECONDS);

        self::assertSame('Basic ' . base64_encode(Pipeline::SK_2 . ':'), $p->http->requests[1]['headers']['Authorization']);
    }

    public function testTheLockAllowsOneRunAtATime(): void
    {
        $p = new Pipeline();
        $lock = new RetryLock($p->db, $p->state);

        self::assertTrue($lock->acquire($p->clock->now()));
        self::assertFalse($lock->acquire($p->clock->now()));
        self::assertNull($p->trigger->runLocked(1, 1.0), 'another run holds it');

        $p->clock->advance(RetryLock::TTL_SECONDS + 1);
        self::assertTrue($lock->acquire($p->clock->now()), 'a lock older than the TTL is taken over');
        $lock->release();
        self::assertTrue($lock->acquire($p->clock->now()));
    }

    public function testTheBudgetStopsTheBatch(): void
    {
        $p = new Pipeline();
        $p->enable();
        $now = $p->clock->now();
        for ($i = 1; $i <= 3; ++$i) {
            $p->queue->enqueue('evt-' . $i, FailedEventQueue::ENDPOINT_PIXEL, 0, ['event' => 'transaction.charge', 'orderId' => (string) $i], 'timeout', $now);
        }
        $p->clock->advance(301);

        $report = $p->runner->run(10, 0.0);

        self::assertTrue($report->budgetExhausted());
        self::assertSame(0, $report->processed());
        self::assertStringContainsString('budget_exhausted=1', $report->summary());
    }

    public function testParkedRefundsAreQueuedAgainByRetryNow(): void
    {
        $p = new Pipeline();
        $p->queue->park('opencart:1:state:11', FailedEventQueue::ENDPOINT_REFUND, 0, ['refundId' => 'opencart:1:state:11'], 'rejected', $p->clock->now());

        self::assertSame(['queued' => 0, 'parked' => 1, 'dead' => 0], $p->queue->counts());
        self::assertSame(1, $p->queue->makeQueuedDue($p->clock->now()));
        self::assertSame(['queued' => 1, 'parked' => 0, 'dead' => 0], $p->queue->counts());
    }

    public function testRetentionBlanksSnapshotsOfOldSentOrdersAndPrunesUnclaimedRows(): void
    {
        $p = (new Pipeline())->enable();
        $p->orders->add(OcFixtures::order('3.0.3.8', 'a-cod-order'));
        $p->snapshots->onOrderAdded(1, 0, new FakeRequest(['vt_vid' => 'vid_12345678', 'policy' => '1'], ['gclid' => 'G1']));
        $p->purchases->onHistory(1, 1);
        $p->snapshots->onOrderAdded(99, 0, new FakeRequest());

        $p->clock->advance(31 * 86400);
        $p->runner->run(RetryRunner::LAZY_BATCH, RetryRunner::LAZY_BUDGET_SECONDS);

        $snapshot = (string) $p->row(1)['snapshot'];
        self::assertStringNotContainsString('vid_12345678', $snapshot);
        self::assertStringNotContainsString('203.0.113.7', $snapshot);
        self::assertStringNotContainsString('G1', $snapshot);
        self::assertTrue(PurchaseLedger::isSent($p->row(1)), 'never touches purchase_sent_at');
        self::assertNull($p->rows->find(99), 'abandoned checkout pruned');
    }

    public function testRetentionKeepsTheRowOfALiveUnpaidOrder(): void
    {
        $p = (new Pipeline())->enable();
        $p->snapshots->onOrderAdded(7, 0, new FakeRequest(['vt_vid' => 'vid_12345678']));
        $p->snapshots->onOrderAdded(8, 0, new FakeRequest());
        $p->snapshots->onOrderAdded(9, 0, new FakeRequest());
        $p->db->pdo->exec('INSERT INTO oc_order (order_id, order_status_id) VALUES (7, 1), (8, 0)');
        $p->ledger->markVoid(9, $p->clock->now());

        $p->clock->advance(31 * 86400);
        $p->runner->run(RetryRunner::LAZY_BATCH, RetryRunner::LAZY_BUDGET_SECONDS);

        self::assertNotNull($p->rows->find(7), 'a bank transfer still waiting for its payment keeps its attribution');
        self::assertNull($p->rows->find(8), 'abandoned checkout (status 0)');
        self::assertNull($p->rows->find(9), 'void');
    }

    public function testACorruptRefundRowGivesItsReservationBackAndIsRecorded(): void
    {
        $p = new Pipeline();
        $p->refundLedger->reserve(1, 'opencart:1:state:11', 'state', 10.0, 'USD');
        $p->queue->enqueue('opencart:1:state:11', FailedEventQueue::ENDPOINT_REFUND, 0, ['refundId' => 'opencart:1:state:11'], 'timeout', $p->clock->now());
        $p->db->pdo->exec("UPDATE oc_axitrace_failed_event SET payload = '[broken'");
        $p->clock->advance(301);

        $p->runner->run(5, 1.5);

        self::assertSame([], $p->refundLedger->forOrder(1));
        self::assertSame(RetryRunner::FAILURE_GIVEN_UP, $p->failures->allWithGlobal(0)[0]['code']);
    }

    public function testGivingUpIsRecordedForTheAdminPage(): void
    {
        $p = $this->queuedPurchase();
        for ($i = 0; $i < 12; ++$i) {
            $p->http->willAnswer(new HttpResponse(503));
            $p->clock->advance(FailedEventQueue::MAX_DELAY_SECONDS + 1);
            $p->trigger->runLocked(RetryRunner::LAZY_BATCH, RetryRunner::LAZY_BUDGET_SECONDS);
        }

        self::assertContains(RetryRunner::FAILURE_GIVEN_UP, array_column($p->failures->allWithGlobal(0), 'code'));
    }

    public function testCronRouteNeedsTheToken(): void
    {
        $p = new Pipeline();
        $p->state->set(StateStore::CRON_TOKEN, str_repeat('ab', 32));
        $cron = new CronResponder($p->trigger, $p->state);

        self::assertSame(403, $cron->respond('wrong')['status']);
        self::assertSame(403, $cron->respond(null)['status']);
        self::assertSame(403, $cron->respond(['x'])['status']);
        self::assertSame(['status' => 200, 'body' => "processed=0 delivered=0 failed=0 dead=0 parked=0\n"], $cron->respond(str_repeat('ab', 32)));
    }

    public function testCronRouteWithoutATokenIsAlwaysForbidden(): void
    {
        $p = new Pipeline();
        $cron = new CronResponder($p->trigger, $p->state);

        self::assertSame(403, $cron->respond('')['status']);
    }

    private function queuedPurchase(): Pipeline
    {
        $p = (new Pipeline())->enable();
        $p->http->willAnswer(HttpResponse::transportError('timeout'));
        $p->orders->add(OcFixtures::order('3.0.3.8', 'a-cod-order'));
        $p->purchases->onHistory(1, 1);
        self::assertCount(1, $p->queueRows());

        return $p;
    }
}
