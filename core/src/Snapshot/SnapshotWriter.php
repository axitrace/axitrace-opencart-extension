<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Snapshot;

use Axitrace\OpenCart\Core\Adapter\ClockInterface;
use Axitrace\OpenCart\Core\Adapter\LoggerInterface;
use Axitrace\OpenCart\Core\Adapter\RequestContextInterface;
use Axitrace\OpenCart\Core\Config\ExtensionConfig;
use Axitrace\OpenCart\Core\Config\FailureRecorder;
use Axitrace\OpenCart\Core\Consent\ConsentMode;
use Axitrace\OpenCart\Core\EventId\Ga4TransactionEventId;
use Axitrace\OpenCart\Core\Purchase\OrderRowRepository;
use Axitrace\OpenCart\Core\Support\Time;
use Axitrace\OpenCart\Core\Support\ErrorText;

/**
 * `addOrder/after` (A4): OpenCart creates the order row inside the buyer's own confirm request, so
 * the attribution snapshot is captured right there and stored with the order's event id. On
 * OpenCart 4 the checkout may edit the order again in the buyer's request (`editOrder/after`):
 * the snapshot of an order that was not claimed yet is refreshed. Never throws.
 */
final class SnapshotWriter
{
    public const FAILURE_CODE = 'order_snapshot';

    private ExtensionConfig $config;
    private OrderRowRepository $rows;
    private SnapshotBuilder $builder;
    private FailureRecorder $failures;
    private LoggerInterface $logger;
    private ClockInterface $clock;

    public function __construct(ExtensionConfig $config, OrderRowRepository $rows, SnapshotBuilder $builder, FailureRecorder $failures, LoggerInterface $logger, ClockInterface $clock)
    {
        $this->config = $config;
        $this->rows = $rows;
        $this->builder = $builder;
        $this->failures = $failures;
        $this->logger = $logger;
        $this->clock = $clock;
    }

    /**
     * @param list<array{productId: int, optionValueIds: list<int>}> $lineOptions the option value
     *        ids of every product of the `addOrder` arguments, in order
     */
    public function onOrderAdded(int $orderId, int $storeId, RequestContextInterface $request, array $lineOptions = []): void
    {
        $this->guarded($orderId, $storeId, function () use ($orderId, $storeId, $request, $lineOptions): void {
            if ($orderId <= 0 || !$this->config->isEnabled($storeId)) {
                return;
            }
            $now = $this->clock->now();
            $this->rows->insertNew(
                $orderId,
                $storeId,
                Ga4TransactionEventId::fromTransaction($this->config->publicKey($storeId), (string) $orderId),
                SnapshotBuilder::withLineOptions($this->builder->build($request, $this->config->consentCookie($storeId), Time::milliseconds($now)), $lineOptions),
                $now
            );
        });
    }

    /**
     * @param list<array{productId: int, optionValueIds: list<int>}> $lineOptions
     */
    public function onOrderEdited(int $orderId, int $storeId, RequestContextInterface $request, array $lineOptions = []): void
    {
        $this->guarded($orderId, $storeId, function () use ($orderId, $storeId, $request, $lineOptions): void {
            if ($orderId <= 0 || !$this->config->isEnabled($storeId)) {
                return;
            }
            if ($this->rows->find($orderId) === null) {
                $this->onOrderAdded($orderId, $storeId, $request, $lineOptions);

                return;
            }
            $now = $this->clock->now();
            $snapshot = SnapshotBuilder::withLineOptions($this->builder->build($request, $this->config->consentCookie($storeId), Time::milliseconds($now)), $lineOptions);
            $this->rows->replaceUnclaimedSnapshot($orderId, $snapshot, $now);
        });
    }

    private function guarded(int $orderId, int $storeId, callable $work): void
    {
        try {
            $work();
        } catch (\Throwable $e) {
            $consequence = ConsentMode::requiresServerConsent($this->config->consentMode($storeId))
                ? 'no consent is recorded for it, so with the consent mode "browser and server-side" its purchase is NOT sent'
                : 'its purchase is sent without browser ids';
            $message = sprintf('recording the attribution of order %d failed (%s: %s); %s.', $orderId, get_class($e), ErrorText::message($e), $consequence);
            try {
                $this->failures->record(self::FAILURE_CODE, $message, $storeId, false, (string) $orderId);
            } catch (\Throwable $recordError) {
                $this->logger->error(sprintf('%s; recording the failure failed too (%s: %s)', $message, get_class($recordError), ErrorText::message($recordError)));
            }
        }
    }
}
