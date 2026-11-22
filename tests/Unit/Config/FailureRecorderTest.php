<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Unit\Config;

use Axitrace\OpenCart\Core\Config\FailureRecorder;
use Axitrace\OpenCart\Core\Install\StateStore;
use Axitrace\OpenCart\Tests\Support\FixedClock;
use Axitrace\OpenCart\Tests\Support\SpyLogger;
use Axitrace\OpenCart\Tests\Support\SqliteDb;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Axitrace\OpenCart\Core\Config\FailureRecorder
 */
final class FailureRecorderTest extends TestCase
{
    private FixedClock $clock;

    private SpyLogger $logger;

    private StateStore $state;

    private FailureRecorder $failures;

    protected function setUp(): void
    {
        $this->clock = new FixedClock();
        $this->logger = new SpyLogger();
        $this->state = new StateStore(SqliteDb::withSchema(), $this->clock);
        $this->failures = new FailureRecorder($this->state, $this->logger, $this->clock);
    }

    public function testRecordsPerStoreAndLogs(): void
    {
        $this->failures->record('delivery_failed', 'Timeout', 1);
        $this->failures->record('secret_key_decrypt', 'Bad key', 1, true);

        self::assertSame(['Timeout'], $this->logger->messages('error'));
        self::assertSame(['Bad key'], $this->logger->messages('critical'));
        self::assertCount(2, $this->failures->all(1));
        self::assertSame([], $this->failures->all(0));
    }

    public function testRepeatsAreThrottledButStillLogged(): void
    {
        $this->failures->record('delivery_failed', 'first', 0);
        $this->clock->advance(60);
        $this->failures->record('delivery_failed', 'second', 0);

        self::assertSame(1, $this->failures->all(0)[0]['count']);
        self::assertSame('first', $this->failures->all(0)[0]['message']);
        self::assertCount(2, $this->logger->messages('error'));

        $this->clock->advance(FailureRecorder::UPDATE_INTERVAL_SECONDS);
        $this->failures->record('delivery_failed', 'third', 0);

        $entry = $this->failures->all(0)[0];
        self::assertSame(2, $entry['count']);
        self::assertSame('third', $entry['message']);
        self::assertSame('2026-11-22T10:00:00+00:00', $entry['first_at']);
    }

    public function testClearingOneCodeKeepsTheOthers(): void
    {
        $this->failures->record('a', 'A', 0);
        $this->failures->record('b', 'B', 0);

        $this->failures->clear('a', 0);

        self::assertSame(['b'], array_column($this->failures->all(0), 'code'));
        $this->failures->clear('b', 0);
        self::assertNull($this->state->get(StateStore::LAST_FAILURE, 0));
    }

    public function testQueueFailuresAreShopWideAndShownWithTheStore(): void
    {
        $this->failures->record('store_one', 'one', 1);
        $this->clock->advance(5);
        $this->failures->recordGlobal('queue_dead', 'dead row');

        self::assertSame(['queue_dead', 'store_one'], array_column($this->failures->allWithGlobal(1), 'code'));
        self::assertSame(['queue_dead'], array_column($this->failures->allWithGlobal(2), 'code'));

        $this->failures->clearGlobal('queue_dead');
        self::assertSame(['store_one'], array_column($this->failures->allWithGlobal(1), 'code'));
    }

    public function testPerOrderFailuresKeepTheLatestMessageAndTheAffectedOrders(): void
    {
        for ($order = 1; $order <= FailureRecorder::MAX_SUBJECTS + 5; ++$order) {
            $this->failures->record('delivery_failed', 'order ' . $order . ' failed', 0, false, (string) $order);
        }

        $entry = $this->failures->all(0)[0];
        self::assertSame('order 25 failed', $entry['message'], 'a new order is always written, throttle or not');
        self::assertCount(FailureRecorder::MAX_SUBJECTS, $entry['subjects']);
        self::assertSame('25', $entry['subjects'][FailureRecorder::MAX_SUBJECTS - 1]);

        $this->failures->clearSubject('delivery_failed', '25', 0);
        self::assertNotContains('25', $this->failures->all(0)[0]['subjects']);
        foreach (range(6, 24) as $order) {
            $this->failures->clearSubject('delivery_failed', (string) $order, 0);
        }
        self::assertTrue($this->failures->all(0)[0]['overflow']);
        self::assertCount(1, $this->failures->all(0), 'orders 1 to 5 fell off the list: nothing proves they were delivered, the entry stays');

        $this->failures->clear('delivery_failed', 0);
        self::assertSame([], $this->failures->all(0), 'the merchant dismissed it');
    }

    public function testAnEntryWithinTheCapGoesWithItsLastOrder(): void
    {
        $this->failures->record('delivery_failed', 'one', 0, false, '1');
        $this->failures->record('delivery_failed', 'two', 0, false, '2');

        $this->failures->clearSubject('delivery_failed', '1', 0);
        self::assertCount(1, $this->failures->all(0));
        $this->failures->clearSubject('delivery_failed', '2', 0);
        self::assertSame([], $this->failures->all(0));
    }

    public function testCorruptStateIsResetWithALogLine(): void
    {
        $this->state->set(StateStore::LAST_FAILURE, '{not json', 0);

        self::assertSame([], $this->failures->all(0));
        self::assertCount(1, $this->logger->messages('error'));
    }
}
