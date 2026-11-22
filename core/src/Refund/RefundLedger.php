<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Refund;

use Axitrace\OpenCart\Core\Adapter\DbGatewayInterface;
use Axitrace\OpenCart\Core\Support\Time;

/**
 * Table `axitrace_refund`: one row per refund the extension reported (or is reporting) for an order.
 *
 * {@see reserve()} is the guard against a double send: `refund_id` is UNIQUE, so of two events
 * for the same status or return only one inserts and sends. A row stays while the refund is
 * delivered or queued (`sent_at` set on delivery); it is released when the refund can never be
 * delivered, so the amounts here are what AxiTrace has received or will receive.
 */
final class RefundLedger
{
    public const KIND_STATE = 'state';
    public const KIND_RETURN = 'return';

    private DbGatewayInterface $db;

    public function __construct(DbGatewayInterface $db)
    {
        $this->db = $db;
    }

    /** True when this request recorded the refund; false when it was recorded before. */
    public function reserve(int $orderId, string $refundId, string $kind, float $amount, string $currency): bool
    {
        if ($kind !== self::KIND_STATE && $kind !== self::KIND_RETURN) {
            throw new \InvalidArgumentException(sprintf('Unknown refund kind "%s".', $kind));
        }

        return $this->db->update(sprintf(
            'INSERT IGNORE INTO `%saxitrace_refund` (`order_id`, `refund_id`, `kind`, `amount`, `currency`)'
            . " VALUES (%d, '%s', '%s', '%s', '%s')",
            $this->db->prefix(),
            $orderId,
            $this->db->escape((string) substr($refundId, 0, 96)),
            $kind,
            number_format($amount, 6, '.', ''),
            $this->db->escape((string) substr(strtoupper($currency), 0, 3))
        )) === 1;
    }

    public function markSent(string $refundId, \DateTimeImmutable $now): void
    {
        $this->db->update(sprintf(
            "UPDATE `%saxitrace_refund` SET `sent_at` = '%s' WHERE `refund_id` = '%s'",
            $this->db->prefix(),
            Time::utc($now),
            $this->db->escape($refundId)
        ));
    }

    /** Forgets a refund that will never reach AxiTrace. */
    public function release(string $refundId): void
    {
        $this->db->update(sprintf(
            "DELETE FROM `%saxitrace_refund` WHERE `refund_id` = '%s'",
            $this->db->prefix(),
            $this->db->escape($refundId)
        ));
    }

    /**
     * @return list<array<string, string|null>>
     */
    public function forOrder(int $orderId): array
    {
        return $this->db->select(sprintf(
            'SELECT * FROM `%saxitrace_refund` WHERE `order_id` = %d ORDER BY `id`',
            $this->db->prefix(),
            $orderId
        ));
    }

    /** The gross amount of every refund recorded for the order. */
    public function totalFor(int $orderId): float
    {
        $total = 0.0;
        foreach ($this->forOrder($orderId) as $row) {
            $total += (float) $row['amount'];
        }

        return $total;
    }
}
