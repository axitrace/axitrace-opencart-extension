<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Retry;

use Axitrace\OpenCart\Core\Adapter\ClockInterface;
use Axitrace\OpenCart\Core\Adapter\LoggerInterface;
use Axitrace\OpenCart\Core\Config\FailureRecorder;
use Axitrace\OpenCart\Core\Http\DeliveryResult;
use Axitrace\OpenCart\Core\Http\SecretKeyRejectedException;
use Axitrace\OpenCart\Core\Normalizer\OrderEventNormalizer;
use Axitrace\OpenCart\Core\Purchase\OrderRowRepository;
use Axitrace\OpenCart\Core\Purchase\PurchaseLedger;
use Axitrace\OpenCart\Core\Purchase\PurchaseSender;
use Axitrace\OpenCart\Core\Refund\RefundLedger;
use Axitrace\OpenCart\Core\Refund\RefundSender;
use Axitrace\OpenCart\Core\Support\ErrorText;

/**
 * Resends due rows of the failed event queue, in a batch and within a time budget (lazy trigger:
 * 20 rows / 1.5 s; cron route: 200 rows). Every row is sent with the settings of ITS store, read
 * now: endpoint and secret key. A delivered purchase marks its order SENT, a delivered refund its
 * `axitrace_refund` row; a refund whose key AxiTrace rejects is parked for "Retry now".
 *
 * Also runs the housekeeping: dead rows older than 30 days are pruned, and the A44 retention pass
 * blanks the snapshot PII of orders sent more than 30 days ago and deletes rows never claimed.
 * Never throws for a row: a row whose handling threw is counted as failed and recorded.
 */
final class RetryRunner
{
    public const LAZY_BATCH = 20;
    public const LAZY_BUDGET_SECONDS = 1.5;
    public const CRON_BATCH = 200;
    public const CRON_BUDGET_SECONDS = 25.0;
    public const RETENTION_DAYS = 30;

    public const FAILURE_CODE = 'retry_row_failed';
    public const FAILURE_DELIVERED_STATE = 'delivered_state_not_saved';

    private FailedEventQueue $queue;
    private PurchaseSender $purchases;
    private RefundSender $refunds;
    private PurchaseLedger $ledger;
    private RefundLedger $refundLedger;
    private OrderRowRepository $rows;
    private FailureRecorder $failures;
    private LoggerInterface $logger;
    private ClockInterface $clock;

    public function __construct(
        FailedEventQueue $queue,
        PurchaseSender $purchases,
        RefundSender $refunds,
        PurchaseLedger $ledger,
        RefundLedger $refundLedger,
        OrderRowRepository $rows,
        FailureRecorder $failures,
        LoggerInterface $logger,
        ClockInterface $clock
    ) {
        $this->queue = $queue;
        $this->purchases = $purchases;
        $this->refunds = $refunds;
        $this->ledger = $ledger;
        $this->refundLedger = $refundLedger;
        $this->rows = $rows;
        $this->failures = $failures;
        $this->logger = $logger;
        $this->clock = $clock;
    }

    public function run(int $batch, float $budgetSeconds): RetryReport
    {
        $start = $this->clock->now();
        $processed = $delivered = $failed = $dead = $parked = 0;
        $exhausted = false;

        try {
            foreach ($this->queue->due($start, $batch) as $event) {
                if (self::elapsed($start, $this->clock->now()) >= $budgetSeconds) {
                    $exhausted = true;
                    break;
                }
                ++$processed;

                try {
                    $outcome = $this->retry($event);
                } catch (\Throwable $e) {
                    $this->rowFailed($event, $e);
                    $outcome = 'failed';
                }

                if ($outcome === 'delivered') {
                    ++$delivered;
                } elseif ($outcome === 'dead') {
                    ++$dead;
                } elseif ($outcome === 'parked') {
                    ++$parked;
                } else {
                    ++$failed;
                }
            }
        } finally {
            $now = $this->clock->now();
            $this->queue->pruneDead($now);
            $this->rows->applyRetention($now, self::RETENTION_DAYS);
            $this->queue->refreshDueAt();
        }

        return new RetryReport($processed, $delivered, $failed, $dead, $parked, $exhausted);
    }

    private function retry(FailedEvent $event): string
    {
        $now = $this->clock->now();
        $payload = $event->decodedPayload();
        if ($payload === null) {
            $this->queue->markDead($event, 'stored payload is not valid JSON', $now);

            return 'dead';
        }

        try {
            $result = $event->isRefund()
                ? $this->refunds->send($payload, $event->storeId())
                : $this->purchases->send($payload, $event->storeId());
        } catch (SecretKeyRejectedException $e) {
            $this->queue->markParked($event, 'AxiTrace rejected the secret key (HTTP 401): enter a valid secret key, then click Retry now.', $now);
            $this->logger->error(sprintf('the refund %s waits for a valid secret key: AxiTrace rejected the current one.', $event->eventId()));

            return 'parked';
        } catch (\Throwable $e) {
            $result = DeliveryResult::retry(sprintf('%s: %s', get_class($e), ErrorText::message($e)));
        }

        if ($result->isSent()) {
            $this->queue->delete($event->id());
            try {
                $this->markDelivered($event, $payload, $now);
            } catch (\Throwable $e) {
                $this->failures->recordGlobal(self::FAILURE_DELIVERED_STATE, sprintf(
                    'The %s %s WAS delivered to AxiTrace, but marking it sent in the shop failed (%s: %s). Do not send it again manually.',
                    $event->isRefund() ? 'refund' : 'purchase',
                    $event->eventId(),
                    get_class($e),
                    ErrorText::message($e)
                ));
            }

            return 'delivered';
        }

        if ($result->isFinalFailure()) {
            $this->queue->markDead($event, $result->error(), $now);
            $this->releaseRefund($event, $payload);

            return 'dead';
        }

        $isDead = $this->queue->recordFailure($event, $result->error(), $now) > 0 && FailedEventQueue::diesAtNextFailure($event);
        if ($isDead) {
            $this->releaseRefund($event, $payload);
            $this->logger->error(sprintf('the %s %s was given up after %d attempts (%s).', $event->isRefund() ? 'refund' : 'purchase', $event->eventId(), FailedEventQueue::MAX_ATTEMPTS, $result->error()));
        }

        return $isDead ? 'dead' : 'failed';
    }

    private function rowFailed(FailedEvent $event, \Throwable $e): void
    {
        $message = sprintf('retrying the %s %s failed (%s: %s).', $event->isRefund() ? 'refund' : 'purchase', $event->eventId(), get_class($e), ErrorText::message($e));
        try {
            $changed = $this->queue->recordFailure($event, substr(sprintf('%s: %s', get_class($e), ErrorText::message($e)), 0, 300), $this->clock->now());
            $message .= $changed === 0 ? ' The row is no longer queued; check the delivery log.' : ' It is tried again after the backoff.';
        } catch (\Throwable $queueError) {
            $message .= sprintf(' Counting the attempt failed too (%s: %s), so it is retried at the next run.', get_class($queueError), ErrorText::message($queueError));
        }
        try {
            $this->failures->recordGlobal(self::FAILURE_CODE, $message);
        } catch (\Throwable $recordError) {
            $this->logger->error(sprintf('%s; recording the failure failed too (%s: %s)', $message, get_class($recordError), ErrorText::message($recordError)));
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function markDelivered(FailedEvent $event, array $payload, \DateTimeImmutable $now): void
    {
        if ($event->isRefund()) {
            if (isset($payload['refundId']) && is_string($payload['refundId'])) {
                $this->refundLedger->markSent($payload['refundId'], $now);
            }

            return;
        }

        $orderId = $payload['orderId'] ?? null;
        if (($payload['event'] ?? null) === OrderEventNormalizer::EVENT && is_string($orderId) && ctype_digit($orderId)) {
            $this->ledger->markSent((int) $orderId, $now);
        }
    }

    /**
     * A refund that will never be delivered no longer counts as reported.
     *
     * @param array<string, mixed> $payload
     */
    private function releaseRefund(FailedEvent $event, array $payload): void
    {
        if ($event->isRefund() && isset($payload['refundId']) && is_string($payload['refundId'])) {
            $this->refundLedger->release($payload['refundId']);
        }
    }

    private static function elapsed(\DateTimeImmutable $start, \DateTimeImmutable $now): float
    {
        return (float) $now->format('U.u') - (float) $start->format('U.u');
    }
}
