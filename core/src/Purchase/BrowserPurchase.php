<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Purchase;

use Axitrace\OpenCart\Core\Adapter\OrderReaderInterface;
use Axitrace\OpenCart\Core\Config\ExtensionConfig;
use Axitrace\OpenCart\Core\EventId\Ga4TransactionEventId;
use Axitrace\OpenCart\Core\Exclusion\CustomerGroupExclusion;
use Axitrace\OpenCart\Core\Normalizer\OrderEventNormalizer;
use Axitrace\OpenCart\Core\Snapshot\SnapshotBuilder;

/**
 * The browser purchase of the success page (`checkout/success` before, while `session.order_id`
 * still exists): pushed into the session outbox only when the order counts as a sale at that
 * moment (its current status sends it, or it was paid with a COD code). Its `eventSalt` is the
 * order row's event id, the one the server purchase carries, so AxiTrace keeps one of them.
 */
final class BrowserPurchase
{
    private ExtensionConfig $config;
    private OrderReaderInterface $orders;
    private OrderRowRepository $rows;
    private PurchaseEligibility $eligibility;
    private PurchaseStatuses $statuses;
    private CustomerGroupExclusion $exclusion;
    private OrderEventNormalizer $normalizer;

    public function __construct(
        ExtensionConfig $config,
        OrderReaderInterface $orders,
        OrderRowRepository $rows,
        PurchaseEligibility $eligibility,
        PurchaseStatuses $statuses,
        CustomerGroupExclusion $exclusion,
        OrderEventNormalizer $normalizer
    ) {
        $this->config = $config;
        $this->orders = $orders;
        $this->rows = $rows;
        $this->eligibility = $eligibility;
        $this->statuses = $statuses;
        $this->exclusion = $exclusion;
        $this->normalizer = $normalizer;
    }

    /**
     * @return array{event: string, eventSalt: string, data: array<string, mixed>}|null the outbox item
     */
    public function forOrder(int $orderId): ?array
    {
        $order = $orderId > 0 ? $this->orders->order($orderId) : null;
        if ($order === null) {
            return null;
        }

        $storeId = $order->storeId();
        if (!$this->config->isEnabled($storeId) || $this->exclusion->excludes($order->customerGroupId(), $storeId)) {
            return null;
        }

        $row = $this->rows->find($orderId);
        if ($row !== null && PurchaseLedger::isVoid($row)) {
            return null;
        }

        $decision = $this->eligibility->decide(
            $order->orderStatusId(),
            $order->paymentCode(),
            false,
            $this->statuses->purchase($storeId),
            $this->config->codCodes($storeId),
            $this->config->refundStatusIds($storeId),
            $this->config->cancelStatusIds($storeId)
        );
        if (!PurchaseDecision::isSend($decision)) {
            return null;
        }

        $eventId = trim((string) ($row['event_id'] ?? ''));
        if ($eventId === '') {
            $eventId = Ga4TransactionEventId::fromTransaction($this->config->publicKey($storeId), (string) $orderId);
        }
        $snapshot = $row !== null ? SnapshotBuilder::decode($row['snapshot'] ?? null) : null;
        $order = $order->withCapturedOptions(SnapshotBuilder::lineOptions($snapshot));

        return [
            'event' => OrderEventNormalizer::EVENT,
            'eventSalt' => $eventId,
            'data' => $this->normalizer->browserPurchase($order, $eventId, $this->config->valueBasis($storeId), $snapshot),
        ];
    }
}
