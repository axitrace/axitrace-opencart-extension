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
    public const FAILURE_GIVEN_UP = 'delivery_given_up';
    public const FAILURE_STALE_CLAIM = 'stale_claim_recovered';
    public const FAILURE_MARKER = 'failure_marker_not_saved';
    public const FAILURE_SWEEP = 'stale_claim_sweep_failed';

    /** A claim without a delivery or a queue row after this long is recovered by {@see sweepStaleClaims()}. */
    public const STALE_CLAIM_MINUTES = 15;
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
            $this->housekeeping($now);
        }

        return new RetryReport($processed, $delivered, $failed, $dead, $parked, $exhausted);
    }

    /** Each step on its own: one that fails is recorded and never stops the next. */
    private function housekeeping(\DateTimeImmutable $now): void
    {
        $steps = [
            'stale claims' => function () use ($now): void {
                $this->sweepStaleClaims($now);
            },
            'dead rows' => function () use ($now): void {
                $this->queue->pruneDead($now);
            },
            'retention' => function () use ($now): void {
                $result = $this->rows->applyRetention($now, self::RETENTION_DAYS);
                if ($result[0] + $result[1] > 0) {
                    $this->logger->info(sprintf('retention: %d snapshots blanked, %d abandoned or void order rows deleted.', $result[0], $result[1]));
                }
            },
            'due time' => function (): void {
                // A claim nothing has queued yet must still wake the lazy trigger.
                $claim = $this->rows->oldestOpenClaim();
                $claimDue = $claim === null ? null : $claim->getTimestamp() + self::STALE_CLAIM_MINUTES * 60;
                $sweepRetryAt = $this->queue->sweepRetryAt();
                if ($claimDue !== null && $sweepRetryAt !== null) {
                    // A sweep in backoff: the claim waits too.
                    $claimDue = max($claimDue, $sweepRetryAt);
                }
                $this->queue->refreshDueAt($claimDue);
            },
        ];
        foreach ($steps as $name => $step) {
            try {
                $step();
            } catch (\Throwable $e) {
                $this->failures->recordGlobal(self::FAILURE_CODE, sprintf('The retry housekeeping step "%s" failed (%s: %s).', $name, get_class($e), ErrorText::message($e)));
            }
        }
    }

    /**
     * Claims that never became SENT and have no queue row (a crash, or a queue write that failed
     * after the delivery failed): queued again from the pending payload with the same eventSalt,
     * or given back when the payload is gone, so the next status change sends the order.
     *
     * @return int how many were recovered
     */
    public function sweepStaleClaims(\DateTimeImmutable $now): int
    {
        $retryAt = $this->queue->sweepRetryAt();
        if ($retryAt !== null && $retryAt > $now->getTimestamp()) {
            return 0;
        }

        $recovered = 0;
        $failed = false;
        foreach ($this->rows->staleClaims($now->modify(sprintf('-%d minutes', self::STALE_CLAIM_MINUTES)), 50) as $row) {
            try {
                $recovered += $this->recoverClaim($row, $now);
            } catch (\Throwable $e) {
                $failed = true;
                $this->failures->recordGlobal(self::FAILURE_SWEEP, sprintf(
                    'Recovering the stale claim of order %d failed (%s: %s); it is tried again after a backoff.',
                    (int) $row['order_id'],
                    get_class($e),
                    ErrorText::message($e)
                ), false, (string) $row['order_id']);
            }
        }

        if ($failed) {
            $this->queue->recordSweepFailure($now);
        } else {
            $this->queue->clearSweepFailures();
        }

        return $recovered;
    }

    /**
     * @param array<string, string|null> $row
     *
     * @return int 1 when the claim was recovered
     */
    private function recoverClaim(array $row, \DateTimeImmutable $now): int
    {
        $orderId = (int) $row['order_id'];
        $eventId = (string) $row['event_id'];
        if ((string) $row['pending_payload'] === PurchaseLedger::DELIVERED) {
            // AxiTrace has it; only the SENT mark was missing.
            $this->ledger->markSent($orderId, $now);
            $this->failures->recordGlobal(self::FAILURE_STALE_CLAIM, sprintf('The purchase of order %d had been delivered but was not marked sent; it is now.', $orderId), false, (string) $orderId);

            return 1;
        }
        $payload = json_decode((string) $row['pending_payload'], true);
        if (is_array($payload) && $eventId !== '') {
            $clean = [];
            foreach ($payload as $key => $value) {
                $clean[(string) $key] = $value;
            }
            $this->queue->enqueue($eventId, FailedEventQueue::ENDPOINT_PIXEL, (int) $row['store_id'], $clean, 'recovered: the purchase was claimed but neither delivered nor queued', $now);
            $what = 'queued again';
        } else {
            $this->ledger->releaseClaim($orderId);
            $what = 'released for the next status change';
        }
        $this->failures->recordGlobal(self::FAILURE_STALE_CLAIM, sprintf(
            'The purchase of order %d was claimed but neither delivered nor queued (an interrupted request or a failed queue write); it was %s.',
            $orderId,
            $what
        ), false, (string) $orderId);

        return 1;
    }

    private function retry(FailedEvent $event): string
    {
        $now = $this->clock->now();
        $payload = $event->decodedPayload();
        if ($payload === null) {
            $this->queue->markDead($event, 'stored payload is not valid JSON', $now);
            if ($event->isRefund()) {
                // A refund row is queued under its refund id: give the reservation back.
                $this->refundLedger->release($event->eventId());
            }
            $this->failures->recordGlobal(self::FAILURE_GIVEN_UP, sprintf(
                'The stored %s %s is not valid JSON and cannot be sent; it was marked failed.',
                $event->isRefund() ? 'refund' : 'purchase',
                $event->eventId()
            ), false, $event->eventId());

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
            // Marked sent first: a crash between the two leaves a queued row (resent, deduplicated
            // by its eventSalt), never a SENT-less claim without a row.
            try {
                $this->markDelivered($event, $payload, $now);
            } catch (\Throwable $e) {
                $this->deliveredPending($event, $payload);
                $this->failures->recordGlobal(self::FAILURE_DELIVERED_STATE, sprintf(
                    'The %s %s WAS delivered to AxiTrace, but marking it sent in the shop failed (%s: %s). Do not send it again manually.',
                    $event->isRefund() ? 'refund' : 'purchase',
                    $event->eventId(),
                    get_class($e),
                    ErrorText::message($e)
                ));
            }
            $this->queue->delete($event->id());

            return 'delivered';
        }

        if ($result->isFinalFailure()) {
            // The terminal marker first: once the row is dead nothing else would set it.
            $this->markPurchaseFailed($event, $payload, $now);
            $this->queue->markDead($event, $result->error(), $now);
            $this->releaseRefund($event, $payload);

            return 'dead';
        }

        $dies = FailedEventQueue::diesAtNextFailure($event);
        if ($dies) {
            $this->markPurchaseFailed($event, $payload, $now);
        }
        $isDead = $this->queue->recordFailure($event, $result->error(), $now) > 0 && $dies;
        if ($isDead) {
            $this->releaseRefund($event, $payload);
            $this->failures->recordGlobal(self::FAILURE_GIVEN_UP, sprintf(
                'The %s %s was given up after %d attempts (%s). It stays in the delivery log for %d days.',
                $event->isRefund() ? 'refund' : 'purchase',
                $event->eventId(),
                FailedEventQueue::MAX_ATTEMPTS,
                $result->error(),
                FailedEventQueue::DEAD_RETENTION_DAYS
            ), false, $event->eventId());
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

    /** @param array<string, mixed> $payload */
    private function orderIdOf(FailedEvent $event, array $payload): ?int
    {
        $orderId = $payload['orderId'] ?? null;
        if (!$event->isRefund() && ($payload['event'] ?? null) === OrderEventNormalizer::EVENT && is_string($orderId) && ctype_digit($orderId)) {
            return (int) $orderId;
        }

        return null;
    }

    /**
     * A purchase that will never be delivered is failed for good: no stale-claim recovery, no refund.
     *
     * @param array<string, mixed> $payload
     */
    private function markPurchaseFailed(FailedEvent $event, array $payload, \DateTimeImmutable $now): void
    {
        $orderId = $this->orderIdOf($event, $payload);
        if ($orderId === null) {
            return;
        }
        try {
            $this->ledger->markFailed($orderId, $now);
        } catch (\Throwable $e) {
            $this->failures->record(self::FAILURE_MARKER, sprintf(
                'The purchase of order %d was refused or given up, but its failure marker was not written (%s: %s); a refund of this order may be reported although AxiTrace never got the purchase.',
                $orderId,
                get_class($e),
                ErrorText::message($e)
            ), $event->storeId(), false, (string) $orderId);
        }
    }

    /**
     * Delivered but not marked sent: the sweep marks it later instead of sending it again.
     *
     * @param array<string, mixed> $payload
     */
    private function deliveredPending(FailedEvent $event, array $payload): void
    {
        $orderId = $this->orderIdOf($event, $payload);
        if ($orderId === null) {
            return;
        }
        try {
            $this->ledger->markDeliveredPending($orderId);
        } catch (\Throwable $e) {
            $this->logger->error(sprintf('order %d: recording its delivery for a later SENT mark failed too (%s: %s); a later retry may send it again, deduplicated by its event id.', $orderId, get_class($e), ErrorText::message($e)));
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
