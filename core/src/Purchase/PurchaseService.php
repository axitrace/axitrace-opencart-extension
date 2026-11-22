<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Purchase;

use Axitrace\OpenCart\Core\Adapter\ClockInterface;
use Axitrace\OpenCart\Core\Adapter\LoggerInterface;
use Axitrace\OpenCart\Core\Adapter\OrderReaderInterface;
use Axitrace\OpenCart\Core\Config\ExtensionConfig;
use Axitrace\OpenCart\Core\Config\FailureRecorder;
use Axitrace\OpenCart\Core\Consent\ConsentGate;
use Axitrace\OpenCart\Core\Cost\ProductCostRepository;
use Axitrace\OpenCart\Core\EventId\Ga4TransactionEventId;
use Axitrace\OpenCart\Core\Exclusion\CustomerGroupExclusion;
use Axitrace\OpenCart\Core\Http\DeliveryResult;
use Axitrace\OpenCart\Core\Normalizer\OrderEventNormalizer;
use Axitrace\OpenCart\Core\Refund\RefundService;
use Axitrace\OpenCart\Core\Retry\FailedEventQueue;
use Axitrace\OpenCart\Core\Retry\RetryRunner;
use Axitrace\OpenCart\Core\Snapshot\SnapshotBuilder;
use Axitrace\OpenCart\Core\Support\ErrorText;

/**
 * The order history event (`addOrderHistory/after` on OpenCart 3, `addHistory/after` on 4): turns
 * each status change into at most one server purchase per order, or a refund or cancellation of a
 * sent one. The same handler serves the buyer's request, payment callbacks and admin changes.
 *
 * Every call: order -> row (created here from the order's own IP and user agent when the
 * `addOrder` event missed it) -> enabled with a public key for the ORDER's store, customer group
 * not excluded, server consent in mode "all" (fail-closed): otherwise void -> state machine
 * ({@see PurchaseEligibility}) -> atomic claim -> normalize -> send synchronously -> SENT on 2xx;
 * an undelivered purchase keeps its claim and goes to the retry queue with the same event id.
 *
 * Never throws: OpenCart adds history without a transaction, and a failure here must never break
 * a checkout. Every failure is logged with class and message and recorded for the admin page.
 */
final class PurchaseService
{
    public const FAILURE_CODE = 'order_history';
    public const FAILURE_SNAPSHOT_MISSING = 'snapshot_missing';
    public const FAILURE_SNAPSHOT_UNREADABLE = 'snapshot_unreadable';
    public const FAILURE_DELIVERED_STATE = 'delivered_state_not_saved';

    private ExtensionConfig $config;
    private OrderReaderInterface $orders;
    private OrderRowRepository $rows;
    private PurchaseEligibility $eligibility;
    private PurchaseStatuses $statuses;
    private PurchaseLedger $ledger;
    private CustomerGroupExclusion $exclusion;
    private ConsentGate $consentGate;
    private OrderEventNormalizer $normalizer;
    private ProductCostRepository $costs;
    private PurchaseSender $sender;
    private RefundService $refunds;
    private FailedEventQueue $queue;
    private FailureRecorder $failures;
    private LoggerInterface $logger;
    private ClockInterface $clock;

    public function __construct(
        ExtensionConfig $config,
        OrderReaderInterface $orders,
        OrderRowRepository $rows,
        PurchaseEligibility $eligibility,
        PurchaseStatuses $statuses,
        PurchaseLedger $ledger,
        CustomerGroupExclusion $exclusion,
        ConsentGate $consentGate,
        OrderEventNormalizer $normalizer,
        ProductCostRepository $costs,
        PurchaseSender $sender,
        RefundService $refunds,
        FailedEventQueue $queue,
        FailureRecorder $failures,
        LoggerInterface $logger,
        ClockInterface $clock
    ) {
        $this->config = $config;
        $this->orders = $orders;
        $this->rows = $rows;
        $this->eligibility = $eligibility;
        $this->statuses = $statuses;
        $this->ledger = $ledger;
        $this->exclusion = $exclusion;
        $this->consentGate = $consentGate;
        $this->normalizer = $normalizer;
        $this->costs = $costs;
        $this->sender = $sender;
        $this->refunds = $refunds;
        $this->queue = $queue;
        $this->failures = $failures;
        $this->logger = $logger;
        $this->clock = $clock;
    }

    public function onHistory(int $orderId, int $statusId): void
    {
        $storeId = null;
        try {
            if ($orderId <= 0) {
                return;
            }
            $order = $this->orders->order($orderId);
            if ($order === null) {
                return;
            }
            $storeId = $order->storeId();
            $this->process($order, $statusId);
        } catch (\Throwable $e) {
            $message = sprintf('handling the status change of order %d to status %d failed (%s: %s)', $orderId, $statusId, get_class($e), ErrorText::message($e));
            try {
                if ($storeId === null) {
                    // The order could not even be read: its store is unknown.
                    $this->failures->recordGlobal(self::FAILURE_CODE, $message, false, (string) $orderId);
                } else {
                    $this->failures->record(self::FAILURE_CODE, $message, $storeId, false, (string) $orderId);
                }
            } catch (\Throwable $recordError) {
                $this->logger->error(sprintf('%s; recording the failure failed too (%s: %s)', $message, get_class($recordError), ErrorText::message($recordError)));
            }
        }
    }

    private function process(OrderData $order, int $statusId): void
    {
        $orderId = $order->orderId();
        $storeId = $order->storeId();
        $row = $this->rows->find($orderId);
        $claimed = $row !== null && PurchaseLedger::isClaimed($row);

        if (!$this->config->isEnabled($storeId)) {
            if ($row !== null && !$claimed) {
                $this->ledger->markVoid($orderId, $this->clock->now());
            }
            $this->logger->info(sprintf('order %d not sent: tracking is off or has no public key for store %d.', $orderId, $storeId));

            return;
        }

        $snapshot = null;
        if (!$claimed) {
            if ($row === null) {
                $row = $this->createRow($order);
            }
            $rawSnapshot = $row['snapshot'] ?? null;
            $snapshot = SnapshotBuilder::decode($rawSnapshot, $this->logger);
            if ($snapshot === null && trim((string) $rawSnapshot) !== '') {
                // Stored but unreadable: an extension bug or a damaged row, never an expected state.
                $this->failures->record(self::FAILURE_SNAPSHOT_UNREADABLE, sprintf(
                    'order %d: its attribution snapshot is stored but unreadable, so the purchase carries no attribution or consent.',
                    $orderId
                ), $storeId, false, (string) $orderId);
            }

            if ($this->exclusion->excludes($order->customerGroupId(), $storeId)) {
                $this->ledger->markVoid($orderId, $this->clock->now());
                $this->logger->info(sprintf('order %d not sent: the customer group is excluded from tracking.', $orderId));

                return;
            }

            $consent = $snapshot['consent'] ?? null;
            if (!$this->consentGate->allowsServerTracking($this->config->consentMode($storeId), is_string($consent) ? $consent : null)) {
                $this->ledger->markVoid($orderId, $this->clock->now());
                if ($snapshot === null || !isset($snapshot['consent'])) {
                    // Not the buyer's choice: nothing recorded the consent of this checkout.
                    $this->failures->record(self::FAILURE_SNAPSHOT_MISSING, sprintf(
                        'order %d not sent: no consent decision was recorded at checkout (the order was created outside the storefront checkout, or the consent cookie was not set), and the consent mode "browser and server-side" requires one.',
                        $orderId
                    ), $storeId, false, (string) $orderId);
                } else {
                    $this->logger->info(sprintf('order %d not sent: the shopper did not consent to server-side tracking.', $orderId));
                }

                return;
            }
        }

        if ($snapshot !== null) {
            $order = $order->withCapturedOptions(SnapshotBuilder::lineOptions($snapshot));
        }

        $decision = $this->eligibility->decide(
            $statusId,
            $order->paymentCode(),
            $claimed,
            $this->statuses->purchase($storeId),
            $this->config->codCodes($storeId),
            $this->config->refundStatusIds($storeId),
            $this->config->cancelStatusIds($storeId)
        );

        switch ($decision) {
            case PurchaseDecision::REFUND:
                $this->refunds->onStatus($orderId, $statusId, false);

                return;
            case PurchaseDecision::CANCEL:
                $this->refunds->onStatus($orderId, $statusId, true);

                return;
            case PurchaseDecision::VOID:
                $this->ledger->markVoid($orderId, $this->clock->now());

                return;
            case PurchaseDecision::NONE:
                return;
        }

        $this->send($order, $row, $snapshot, $decision, $statusId);
    }

    /**
     * @param array<string, string|null>  $row
     * @param array<string, mixed>|null   $snapshot
     */
    private function send(OrderData $order, array $row, ?array $snapshot, string $decision, int $statusId): void
    {
        $orderId = $order->orderId();
        $storeId = $order->storeId();
        if (!$this->ledger->claim($orderId, $decision, $this->clock->now())) {
            return;
        }

        try {
            $productIds = [];
            foreach ($order->lines() as $line) {
                $productIds[] = $line->productId();
            }
            $payload = $this->normalizer->normalize(
                $order,
                $this->eventId($row, $order),
                $this->config->publicKey($storeId),
                $this->config->valueBasis($storeId),
                $snapshot,
                $decision,
                $statusId,
                $this->costs->forProducts($productIds)
            );
            // Kept until delivered: a claim whose queue write fails is recovered from it.
            $this->rows->setPendingPayload($orderId, $payload);
        } catch (\Throwable $e) {
            // Nothing left the shop: give the claim back so the next status change tries again.
            $this->releaseClaim($orderId, $storeId, $e);

            throw $e;
        }

        try {
            $result = $this->sender->send($payload, $storeId);
        } catch (\Throwable $e) {
            // Whether the request left is unknown: the same event id makes a resend safe.
            $result = DeliveryResult::retry(sprintf('%s: %s', get_class($e), ErrorText::message($e)));
        }

        if ($result->isSent()) {
            try {
                $this->ledger->markSent($orderId, $this->clock->now());
            } catch (\Throwable $e) {
                // Two separate writes: the due time first, so the sweep runs even if the second fails.
                $this->wakeSweep();
                $this->afterFailure(function () use ($orderId): void {
                    $this->ledger->markDeliveredPending($orderId);
                });
                // AxiTrace has it: say so plainly, so nobody re-sends it by hand.
                $this->failures->record(self::FAILURE_DELIVERED_STATE, sprintf(
                    'The purchase of order %d WAS delivered to AxiTrace, but marking it sent in the shop failed (%s: %s). Do not send it again manually.',
                    $orderId,
                    get_class($e),
                    ErrorText::message($e)
                ), $storeId, false, (string) $orderId);
            }

            return;
        }

        $eventId = (string) $payload['eventSalt'];
        if ($result->isFinalFailure()) {
            // The terminal marker on its own, before the dead row: its failure is not a queue failure.
            try {
                $this->ledger->markFailed($orderId, $this->clock->now());
            } catch (\Throwable $e) {
                $this->failures->record(RetryRunner::FAILURE_MARKER, sprintf(
                    'The purchase of order %d was refused by AxiTrace, but its failure marker was not written (%s: %s); a refund of this order may be reported although AxiTrace never got the purchase.',
                    $orderId,
                    get_class($e),
                    ErrorText::message($e)
                ), $storeId, false, (string) $orderId);
            }
        }
        try {
            if ($result->isFinalFailure()) {
                $this->queue->addDead($eventId, FailedEventQueue::ENDPOINT_PIXEL, $storeId, $payload, $result->error(), $this->clock->now());
            } else {
                $this->queue->enqueue($eventId, FailedEventQueue::ENDPOINT_PIXEL, $storeId, $payload, $result->error(), $this->clock->now());
            }
        } catch (\Throwable $e) {
            // Neither delivered nor queued. The claim and its pending payload stay: the retry
            // runner's stale-claim sweep queues it again with the same eventSalt. The due time
            // makes the lazy trigger run even on a shop without cron and with nothing queued. A
            // refused purchase (failed for good) needs no recovery.
            if (!$result->isFinalFailure()) {
                $this->wakeSweep();
            }
            $this->failures->record(PurchaseSender::FAILURE_QUEUE_WRITE, sprintf(
                'The purchase of order %d was not delivered (%s) and could not be queued for a retry (%s: %s); it is queued again by the next retry run.',
                $orderId,
                $result->error(),
                get_class($e),
                ErrorText::message($e)
            ), $storeId, false, (string) $orderId);
        }
    }

    /** The lazy trigger runs once the claim is stale, so the sweep recovers it. */
    private function wakeSweep(): void
    {
        $this->afterFailure(function (): void {
            $this->queue->markDueBy($this->clock->now()->modify(sprintf('+%d minutes', RetryRunner::STALE_CLAIM_MINUTES)));
        });
    }

    /** A follow-up write after a failure: its own failure is logged, never hides the first one. */
    private function afterFailure(callable $work): void
    {
        try {
            $work();
        } catch (\Throwable $e) {
            $this->logger->error(sprintf('a follow-up write after a failed delivery step failed too (%s: %s)', get_class($e), ErrorText::message($e)));
        }
    }

    /** Gives a claim back; a failure here is recorded without hiding the error that caused it. */
    private function releaseClaim(int $orderId, int $storeId, \Throwable $cause): void
    {
        try {
            $this->ledger->releaseClaim($orderId);
        } catch (\Throwable $e) {
            $this->wakeSweep();
            $this->failures->record(self::FAILURE_CODE, sprintf(
                'order %d: building its purchase failed (%s: %s) and giving its claim back failed too (%s: %s); the retry run recovers the claim.',
                $orderId,
                get_class($cause),
                ErrorText::message($cause),
                get_class($e),
                ErrorText::message($e)
            ), $storeId, false, (string) $orderId);
        }
    }

    /**
     * @return array<string, string|null>
     */
    private function createRow(OrderData $order): array
    {
        $this->rows->insertNew(
            $order->orderId(),
            $order->storeId(),
            Ga4TransactionEventId::fromTransaction($this->config->publicKey($order->storeId()), (string) $order->orderId()),
            SnapshotBuilder::fromOrderRow($order->ip(), $order->forwardedIp(), $order->userAgent()),
            $this->clock->now()
        );

        $row = $this->rows->find($order->orderId());
        if ($row === null) {
            throw new \RuntimeException(sprintf('The axitrace_order row of order %d could not be created.', $order->orderId()));
        }

        return $row;
    }

    /**
     * @param array<string, string|null> $row
     */
    private function eventId(array $row, OrderData $order): string
    {
        $eventId = trim((string) ($row['event_id'] ?? ''));

        return $eventId !== '' ? $eventId : Ga4TransactionEventId::fromTransaction($this->config->publicKey($order->storeId()), (string) $order->orderId());
    }
}
