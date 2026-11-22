<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Retry;

use Axitrace\OpenCart\Core\Adapter\ClockInterface;
use Axitrace\OpenCart\Core\Adapter\DeferredTaskSchedulerInterface;
use Axitrace\OpenCart\Core\Adapter\LoggerInterface;
use Axitrace\OpenCart\Core\Config\FailureRecorder;
use Axitrace\OpenCart\Core\Support\ErrorText;

/**
 * Retries without a system cron (A56): the storefront header event and the admin page load run a
 * small batch at the end of their request, but only when `retry_due_at` says something is due - a
 * request with nothing to do costs one state read.
 *
 * Storefront requests run the batch only when the response can be finished first (PHP-FPM's
 * fastcgi_finish_request()): a shopper never waits for a retry. Admin requests also run it at
 * shutdown without FastCGI. One run at a time ({@see RetryLock}); 20 rows, 1.5 s budget.
 */
final class LazyTrigger
{
    public const FAILURE_CODE = 'retry_run';

    private FailedEventQueue $queue;
    private RetryLock $lock;
    private RetryRunner $runner;
    private DeferredTaskSchedulerInterface $scheduler;
    private FailureRecorder $failures;
    private LoggerInterface $logger;
    private ClockInterface $clock;

    public function __construct(
        FailedEventQueue $queue,
        RetryLock $lock,
        RetryRunner $runner,
        DeferredTaskSchedulerInterface $scheduler,
        FailureRecorder $failures,
        LoggerInterface $logger,
        ClockInterface $clock
    ) {
        $this->queue = $queue;
        $this->lock = $lock;
        $this->runner = $runner;
        $this->scheduler = $scheduler;
        $this->failures = $failures;
        $this->logger = $logger;
        $this->clock = $clock;
    }

    /**
     * @return bool true when a run was scheduled for the end of this request
     */
    public function maybeSchedule(bool $storefront): bool
    {
        try {
            $dueAt = $this->queue->dueAt();
        } catch (\Throwable $e) {
            $this->failed(sprintf('the retry queue could not be read (%s: %s).', get_class($e), ErrorText::message($e)));

            return false;
        }
        if ($dueAt === null || $dueAt > $this->clock->now()->getTimestamp()) {
            return false;
        }
        if ($storefront && !$this->scheduler->canFinishResponseFirst()) {
            return false;
        }

        $this->scheduler->defer(function (): void {
            $this->runLocked(RetryRunner::LAZY_BATCH, RetryRunner::LAZY_BUDGET_SECONDS);
        });

        return true;
    }

    /** Runs one batch under the lock. Null when another run holds the lock. Never throws. */
    public function runLocked(int $batch, float $budgetSeconds): ?RetryReport
    {
        try {
            if (!$this->lock->acquire($this->clock->now())) {
                return null;
            }
        } catch (\Throwable $e) {
            $this->failed(sprintf('the retry lock could not be taken (%s: %s); queued deliveries are retried at the next run.', get_class($e), ErrorText::message($e)));

            return null;
        }

        try {
            return $this->runner->run($batch, $budgetSeconds);
        } catch (\Throwable $e) {
            $this->failed(sprintf('the retry run failed (%s: %s); queued deliveries are retried at the next run.', get_class($e), ErrorText::message($e)));

            return new RetryReport();
        } finally {
            try {
                $this->lock->release();
            } catch (\Throwable $e) {
                $this->logger->error(sprintf('the retry lock could not be released (%s: %s); it expires after %d s', get_class($e), ErrorText::message($e), RetryLock::TTL_SECONDS));
            }
        }
    }

    private function failed(string $message): void
    {
        try {
            $this->failures->recordGlobal(self::FAILURE_CODE, $message);
        } catch (\Throwable $e) {
            $this->logger->error(sprintf('%s; recording the failure failed too (%s: %s)', $message, get_class($e), ErrorText::message($e)));
        }
    }
}
