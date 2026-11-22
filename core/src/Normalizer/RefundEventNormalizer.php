<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Normalizer;

use Axitrace\OpenCart\Core\Purchase\OrderData;
use Axitrace\OpenCart\Core\Purchase\OrderLine;

/**
 * Builds the `POST /v1/refund` bodies, the AxiTrace refund contract shared with the Shopware and
 * PrestaShop integrations:
 *
 *   { orderId, refundId, refundedAt, amount, currency, isCancellation,
 *     lines: [{ sku, externalId, quantity, amount }] }
 *
 * `orderId` is `(string) order_id`, the identifier the purchase was sent under. Every amount is
 * GROSS and in the ORDER currency (A9). Two sources, each with a deterministic `refundId`, so a
 * repeated event or a retry never counts twice:
 *  - a refund or cancel status of a sent order: `opencart:<order_id>:state:<order_status_id>`,
 *    amount = the gross order total minus every refund already reported;
 *  - a return with a refund action: `opencart:<order_id>:return:<return_id>`, amount = gross unit
 *    price x returned quantity, capped at what is still refundable.
 * Pure: no I/O.
 */
final class RefundEventNormalizer
{
    /**
     * @return array<string, mixed>
     */
    public function state(OrderData $order, int $statusId, bool $isCancellation, float $amount, \DateTimeImmutable $now): array
    {
        $lines = [];
        foreach ($order->lines() as $line) {
            if ($line->quantity() > 0) {
                $lines[] = self::line($line, $line->quantity(), OrderAmounts::unitPrice($line, $order->currencyValue(), true) * $line->quantity());
            }
        }

        return self::body($order, self::stateRefundId($order->orderId(), $statusId), $now, $amount, $isCancellation, $lines);
    }

    /**
     * @return array<string, mixed>
     */
    public function returned(OrderData $order, int $returnId, OrderLine $line, int $quantity, float $amount, \DateTimeImmutable $now): array
    {
        return self::body($order, self::returnRefundId($order->orderId(), $returnId), $now, $amount, false, [self::line($line, $quantity, $amount)]);
    }

    public static function stateRefundId(int $orderId, int $statusId): string
    {
        return sprintf('%s%d:state:%d', OrderEventNormalizer::EXTERNAL_ID_PREFIX, $orderId, $statusId);
    }

    public static function returnRefundId(int $orderId, int $returnId): string
    {
        return sprintf('%s%d:return:%d', OrderEventNormalizer::EXTERNAL_ID_PREFIX, $orderId, $returnId);
    }

    /**
     * @return array{sku: string, externalId: string, quantity: int, amount: float}
     */
    private static function line(OrderLine $line, int $quantity, float $amount): array
    {
        return [
            'sku' => $line->model() !== '' ? $line->model() : (string) $line->productId(),
            'externalId' => OrderEventNormalizer::externalIdFor($line->productId()),
            'quantity' => max(0, $quantity),
            'amount' => OrderAmounts::money($amount),
        ];
    }

    /**
     * @param list<array{sku: string, externalId: string, quantity: int, amount: float}> $lines
     *
     * @return array<string, mixed>
     */
    private static function body(OrderData $order, string $refundId, \DateTimeImmutable $refundedAt, float $amount, bool $isCancellation, array $lines): array
    {
        return [
            'orderId' => (string) $order->orderId(),
            'refundId' => $refundId,
            'refundedAt' => $refundedAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            'amount' => OrderAmounts::money($amount),
            'currency' => $order->currencyCode(),
            'isCancellation' => $isCancellation,
            'lines' => $lines,
        ];
    }
}
