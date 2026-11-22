<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Admin;

use Axitrace\OpenCart\Core\Adapter\ClockInterface;
use Axitrace\OpenCart\Core\Adapter\TranslatorInterface;
use Axitrace\OpenCart\Core\Retry\FailedEventQueue;
use Axitrace\OpenCart\Core\Retry\LazyTrigger;
use Axitrace\OpenCart\Core\Retry\RetryReport;
use Axitrace\OpenCart\Core\Retry\RetryRunner;

/**
 * The delivery log of the settings page: the newest {@see LIMIT} rows of the retry queue (queued,
 * parked and failed) and "Retry now", which makes every queued and parked row due and runs one
 * batch at once under the retry lock.
 */
final class DeliveryLog
{
    public const LIMIT = 50;

    /** "Retry now" runs in an admin request: a bounded batch, never the whole cron budget. */
    public const RETRY_NOW_BUDGET_SECONDS = 10.0;

    public const MESSAGE_KEYS = [
        'log_type_refund', 'log_type_purchase', 'log_status_queued', 'log_status_parked', 'log_status_dead',
        'retry_locked', 'retry_nothing', 'retry_summary',
    ];

    private FailedEventQueue $queue;
    private LazyTrigger $trigger;
    private TranslatorInterface $translator;
    private ClockInterface $clock;

    public function __construct(FailedEventQueue $queue, LazyTrigger $trigger, TranslatorInterface $translator, ClockInterface $clock)
    {
        $this->queue = $queue;
        $this->trigger = $trigger;
        $this->translator = $translator;
        $this->clock = $clock;
    }

    /**
     * @return list<array{event_id: string, type: string, status: string, failed: bool, attempts: int, next_attempt_at: string, last_error: string, created_at: string}>
     */
    public function entries(): array
    {
        $t = $this->translator;
        $entries = [];
        foreach ($this->queue->recent(self::LIMIT) as $event) {
            $queued = $event->status() === FailedEventQueue::STATUS_QUEUED;
            if ($queued) {
                $status = $t->trans('log_status_queued');
            } elseif ($event->status() === FailedEventQueue::STATUS_PARKED) {
                $status = $t->trans('log_status_parked');
            } else {
                $status = $t->trans('log_status_dead');
            }
            $entries[] = [
                'event_id' => $event->eventId(),
                'type' => $t->trans($event->isRefund() ? 'log_type_refund' : 'log_type_purchase'),
                'status' => $status,
                'failed' => !$queued,
                'attempts' => $event->attempts(),
                'next_attempt_at' => $queued ? $event->nextAttemptAt() : '',
                'last_error' => $event->lastError(),
                'created_at' => $event->createdAt(),
            ];
        }

        return $entries;
    }

    /** Queued and parked rows are sent at once. Null when another retry run holds the lock. */
    public function retryNow(): ?RetryReport
    {
        $counts = $this->queue->counts();
        if ($counts['queued'] + $counts['parked'] === 0) {
            return new RetryReport();
        }

        $this->queue->makeQueuedDue($this->clock->now());

        return $this->trigger->runLocked(RetryRunner::CRON_BATCH, self::RETRY_NOW_BUDGET_SECONDS);
    }

    public function summary(?RetryReport $report): string
    {
        $t = $this->translator;
        if ($report === null) {
            return $t->trans('retry_locked');
        }
        if ($report->processed() === 0) {
            return $t->trans('retry_nothing');
        }

        return $t->trans('retry_summary', [
            'processed' => $report->processed(),
            'delivered' => $report->delivered(),
            'failed' => $report->failed(),
            'dead' => $report->dead(),
            'parked' => $report->parked(),
        ]);
    }
}
