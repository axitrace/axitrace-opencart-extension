<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Refund;

use Axitrace\OpenCart\Core\Adapter\ClockInterface;
use Axitrace\OpenCart\Core\Adapter\LoggerInterface;
use Axitrace\OpenCart\Core\Adapter\OrderReaderInterface;
use Axitrace\OpenCart\Core\Config\ExtensionConfig;
use Axitrace\OpenCart\Core\Config\FailureRecorder;
use Axitrace\OpenCart\Core\Config\StoreCredentials;
use Axitrace\OpenCart\Core\Http\DeliveryResult;
use Axitrace\OpenCart\Core\Http\SecretKeyRejectedException;
use Axitrace\OpenCart\Core\Normalizer\OrderAmounts;
use Axitrace\OpenCart\Core\Normalizer\RefundEventNormalizer;
use Axitrace\OpenCart\Core\Purchase\OrderData;
use Axitrace\OpenCart\Core\Purchase\OrderLine;
use Axitrace\OpenCart\Core\Purchase\OrderRowRepository;
use Axitrace\OpenCart\Core\Purchase\PurchaseLedger;
use Axitrace\OpenCart\Core\Retry\FailedEventQueue;
use Axitrace\OpenCart\Core\Support\ErrorText;

/**
 * Reports refunds and cancellations of orders whose purchase the extension sent (T10, A9), for
 * profit only: they never reach an ad platform and never change revenue or ROAS.
 *
 *  - a refund status (default Refunded 11, Reversed 12, Chargeback 13) or a cancel status
 *    (default Canceled 7, Denied 8, Failed 10, Expired 14, Voided 16) of a sent order: one refund
 *    of the rest of the gross order total ({@see onStatus()}); a cancel status sets isCancellation;
 *  - a return edited to a refund action (default Refunded 1): one line refund of gross unit price
 *    x returned quantity, capped at what is still refundable ({@see onReturn()}). A later Refunded
 *    status then refunds only the remainder.
 *
 * Sent only for an order whose purchase was claimed and not refused or given up (a dead pixel row:
 * AxiTrace never got the purchase, so no refund either), with tracking enabled and a
 * secret key for the ORDER's store. No key is an expected setup, logged as info.
 * `axitrace_refund` guarantees one send per refund id. Never throws.
 */
final class RefundService
{
    public const FAILURE_CODE = 'refund_failed';
    public const FAILURE_QUEUE_WRITE = 'refund_queue_write_failed';

    /** Amounts below half a cent are "nothing left". */
    private const EPSILON = 0.005;

    private ExtensionConfig $config;
    private StoreCredentials $credentials;
    private OrderRowRepository $rows;
    private OrderReaderInterface $orders;
    private RefundEventNormalizer $normalizer;
    private RefundLedger $ledger;
    private RefundSender $sender;
    private FailedEventQueue $queue;
    private FailureRecorder $failures;
    private LoggerInterface $logger;
    private ClockInterface $clock;

    public function __construct(
        ExtensionConfig $config,
        StoreCredentials $credentials,
        OrderRowRepository $rows,
        OrderReaderInterface $orders,
        RefundEventNormalizer $normalizer,
        RefundLedger $ledger,
        RefundSender $sender,
        FailedEventQueue $queue,
        FailureRecorder $failures,
        LoggerInterface $logger,
        ClockInterface $clock
    ) {
        $this->config = $config;
        $this->credentials = $credentials;
        $this->rows = $rows;
        $this->orders = $orders;
        $this->normalizer = $normalizer;
        $this->ledger = $ledger;
        $this->sender = $sender;
        $this->queue = $queue;
        $this->failures = $failures;
        $this->logger = $logger;
        $this->clock = $clock;
    }

    /** A refund or cancel status of an order (called by the purchase service). */
    public function onStatus(int $orderId, int $statusId, bool $isCancellation): void
    {
        $this->guarded($orderId, 'status refund', function () use ($orderId, $statusId, $isCancellation): void {
            $order = $this->context($orderId);
            if ($order === null) {
                return;
            }

            $state = $isCancellation ? OrderRowRepository::REFUND_CANCELLED : OrderRowRepository::REFUND_FULL;
            $rest = round(OrderAmounts::gross($order) - $this->ledger->totalFor($orderId), 2);
            if ($rest < self::EPSILON) {
                $this->rows->setRefundState($orderId, $state, $this->clock->now());

                return;
            }

            $body = $this->normalizer->state($order, $statusId, $isCancellation, $rest, $this->clock->now());
            if ($this->dispatch($order, RefundLedger::KIND_STATE, $body)) {
                $this->rows->setRefundState($orderId, $state, $this->clock->now());
            }
        });
    }

    /** A return saved in the admin (`editReturn/after`). */
    public function onReturn(ReturnRecord $return): void
    {
        $orderId = $return->orderId();
        $this->guarded($orderId, 'return', function () use ($return, $orderId): void {
            if ($return->returnId() <= 0 || $return->quantity() <= 0) {
                return;
            }

            $order = $this->context($orderId);
            if ($order === null) {
                return;
            }

            $storeId = $order->storeId();
            if (!$this->config->returnsRefundEnabled($storeId) || !in_array($return->returnActionId(), $this->config->returnActionIds($storeId), true)) {
                return;
            }

            $line = self::lineOf($order, $return->productId());
            if ($line === null) {
                $this->logger->info(sprintf('return %d of order %d not reported: the product %d is not on the order.', $return->returnId(), $orderId, $return->productId()));

                return;
            }

            $quantity = min($return->quantity(), max(1, $line->quantity()));
            $remaining = round(OrderAmounts::gross($order) - $this->ledger->totalFor($orderId), 2);
            $amount = min(OrderAmounts::unitPrice($line, $order->currencyValue(), true) * $quantity, $remaining);
            if ($amount < self::EPSILON) {
                return;
            }

            $body = $this->normalizer->returned($order, $return->returnId(), $line, $quantity, $amount, $this->clock->now());
            if ($this->dispatch($order, RefundLedger::KIND_RETURN, $body)) {
                $full = $this->ledger->totalFor($orderId) >= OrderAmounts::gross($order) - self::EPSILON;
                $this->rows->setRefundState($orderId, $full ? OrderRowRepository::REFUND_FULL : OrderRowRepository::REFUND_PARTIAL, $this->clock->now());
            }
        });
    }

    /** The order when a refund may be reported for it; null otherwise. */
    private function context(int $orderId): ?OrderData
    {
        $row = $orderId > 0 ? $this->rows->find($orderId) : null;
        if ($row === null || !PurchaseLedger::isClaimed($row)) {
            // Never sent (or placed before the extension was installed): AxiTrace has nothing to reduce.
            return null;
        }
        if (!PurchaseLedger::isSent($row) && $this->queue->hasStatus((string) $row['event_id'], FailedEventQueue::ENDPOINT_PIXEL, FailedEventQueue::STATUS_DEAD)) {
            // The purchase was refused or given up: AxiTrace never got it, so no refund either.
            $this->logger->info(sprintf('refund of order %d not reported: its purchase was refused by AxiTrace or given up.', $orderId));

            return null;
        }

        $order = $this->orders->order($orderId);
        if ($order === null) {
            return null;
        }
        if (!$order->hasUsableCurrencyValue()) {
            throw new \RuntimeException(sprintf('order %d: its currency_value is not a positive number, so no refund amount can be computed', $orderId));
        }

        $storeId = $order->storeId();
        if (!$this->config->isEnabled($storeId)) {
            return null;
        }
        if ($this->credentials->secretKeyValue($storeId) === '') {
            $this->logger->info(sprintf('refund of order %d not reported: no secret key is configured (refunds are sent with the secret key only).', $orderId));

            return null;
        }

        return $order;
    }

    /**
     * Records the refund once, sends it, and queues it when AxiTrace was not reached. Returns true
     * when the refund is delivered or waits in the queue (it counts as reported).
     *
     * @param array<string, mixed> $body
     */
    private function dispatch(OrderData $order, string $kind, array $body): bool
    {
        $orderId = $order->orderId();
        $storeId = $order->storeId();
        $refundId = (string) $body['refundId'];
        $amount = is_float($body['amount']) ? $body['amount'] : 0.0;
        if (!$this->ledger->reserve($orderId, $refundId, $kind, $amount, $order->currencyCode())) {
            return false; // reported before: the same status or return seen again
        }

        try {
            $result = $this->sender->send($body, $storeId);
        } catch (SecretKeyRejectedException $e) {
            return $this->queueWrite($orderId, $refundId, $storeId, 'AxiTrace rejected the secret key', function () use ($refundId, $storeId, $body): void {
                $this->queue->park($refundId, FailedEventQueue::ENDPOINT_REFUND, $storeId, $body, 'AxiTrace rejected the secret key (HTTP 401): enter a valid secret key, then click Retry now.', $this->clock->now());
            });
        } catch (\Throwable $e) {
            $result = DeliveryResult::retry(sprintf('%s: %s', get_class($e), ErrorText::message($e)));
        }

        if ($result->isSent()) {
            $this->ledger->markSent($refundId, $this->clock->now());

            return true;
        }
        if ($result->isFinalFailure()) {
            $this->ledger->release($refundId);
            $this->queueWrite($orderId, $refundId, $storeId, $result->error(), function () use ($refundId, $storeId, $body, $result): void {
                $this->queue->addDead($refundId, FailedEventQueue::ENDPOINT_REFUND, $storeId, $body, $result->error(), $this->clock->now());
            });

            return false;
        }

        return $this->queueWrite($orderId, $refundId, $storeId, $result->error(), function () use ($refundId, $storeId, $body, $result): void {
            $this->queue->enqueue($refundId, FailedEventQueue::ENDPOINT_REFUND, $storeId, $body, $result->error(), $this->clock->now());
        });
    }

    /** Runs one queue write; on failure releases the reservation, records the failure and returns false. */
    private function queueWrite(int $orderId, string $refundId, int $storeId, string $deliveryError, callable $write): bool
    {
        try {
            $write();

            return true;
        } catch (\Throwable $e) {
            $message = sprintf(
                'The refund %s of order %d was not delivered (%s) and could not be written to the retry queue (%s: %s); report it manually.',
                $refundId,
                $orderId,
                $deliveryError,
                get_class($e),
                ErrorText::message($e)
            );
            try {
                $this->ledger->release($refundId);
            } catch (\Throwable $releaseError) {
                $message .= sprintf(' Releasing its reservation failed too (%s: %s).', get_class($releaseError), ErrorText::message($releaseError));
            }
            $this->failures->record(self::FAILURE_QUEUE_WRITE, $message, $storeId);

            return false;
        }
    }

    private static function lineOf(OrderData $order, int $productId): ?OrderLine
    {
        foreach ($order->lines() as $line) {
            if ($line->productId() === $productId) {
                return $line;
            }
        }

        return null;
    }

    private function guarded(int $orderId, string $what, callable $work): void
    {
        try {
            $work();
        } catch (\Throwable $e) {
            $message = sprintf('reporting the %s of order %d failed (%s: %s)', $what, $orderId, get_class($e), ErrorText::message($e));
            try {
                $row = $orderId > 0 ? $this->rows->find($orderId) : null;
                if ($row === null) {
                    $this->failures->recordGlobal(self::FAILURE_CODE, $message, false, (string) $orderId);
                } else {
                    $this->failures->record(self::FAILURE_CODE, $message, (int) $row['store_id'], false, (string) $orderId);
                }
            } catch (\Throwable $recordError) {
                $this->logger->error(sprintf('%s; recording the failure failed too (%s: %s)', $message, get_class($recordError), ErrorText::message($recordError)));
            }
        }
    }
}
