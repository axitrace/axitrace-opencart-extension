<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Purchase;

use Axitrace\OpenCart\Core\Adapter\DbGatewayInterface;
use Axitrace\OpenCart\Core\Support\Time;

/**
 * The purchase bookkeeping of `axitrace_order`: NEW -> CLAIMED (`purchase_claimed_at`) -> SENT
 * (`purchase_sent_at`); NEW -> VOID (`voided_at`).
 *
 * {@see claim()} is the one guarantee against a second send: an atomic UPDATE that only one
 * request can win, whatever the number of history events firing for the order (the buyer's
 * request, a payment callback, an admin status change, two processes at once).
 */
final class PurchaseLedger
{
    /** `pending_payload` of a purchase AxiTrace accepted whose SENT mark could not be written. */
    public const DELIVERED = 'delivered';

    private DbGatewayInterface $db;

    public function __construct(DbGatewayInterface $db)
    {
        $this->db = $db;
    }

    /** True when this request won the claim; false when the order was claimed before (or has no row). */
    public function claim(int $orderId, string $trigger, \DateTimeImmutable $now): bool
    {
        if (!PurchaseDecision::isSend($trigger)) {
            throw new \InvalidArgumentException(sprintf('Only a send decision can claim an order, got "%s".', $trigger));
        }

        return $this->db->update(sprintf(
            "UPDATE `%saxitrace_order` SET `purchase_claimed_at` = '%s', `send_trigger` = '%s', `voided_at` = NULL, `updated_at` = '%s'"
            . ' WHERE `order_id` = %d AND `purchase_claimed_at` IS NULL',
            $this->db->prefix(),
            Time::utc($now),
            $trigger,
            Time::utc($now),
            $orderId
        )) === 1;
    }

    public function markSent(int $orderId, \DateTimeImmutable $now): void
    {
        $this->db->update(sprintf(
            "UPDATE `%saxitrace_order` SET `purchase_sent_at` = '%s', `pending_payload` = NULL, `updated_at` = '%s' WHERE `order_id` = %d AND `purchase_sent_at` IS NULL",
            $this->db->prefix(),
            Time::utc($now),
            Time::utc($now),
            $orderId
        ));
    }

    /**
     * Gives the claim back when the purchase never left the shop (the payload could not be built,
     * or it could neither be delivered nor queued), so the next status change tries again.
     */
    public function releaseClaim(int $orderId): void
    {
        $this->db->update(sprintf(
            'UPDATE `%saxitrace_order` SET `purchase_claimed_at` = NULL, `send_trigger` = NULL, `pending_payload` = NULL WHERE `order_id` = %d AND `purchase_sent_at` IS NULL',
            $this->db->prefix(),
            $orderId
        ));
    }

    /**
     * Terminal: AxiTrace refused the purchase or it was given up after every retry. The pending
     * payload goes, the stale-claim sweep never touches it, and no refund is reported for it
     * (the queue row that said so is pruned after 30 days; this marker stays).
     */
    public function markFailed(int $orderId, \DateTimeImmutable $now): void
    {
        $this->db->update(sprintf(
            "UPDATE `%saxitrace_order` SET `purchase_failed_at` = '%s', `pending_payload` = NULL, `updated_at` = '%s' WHERE `order_id` = %d AND `purchase_sent_at` IS NULL",
            $this->db->prefix(),
            Time::utc($now),
            Time::utc($now),
            $orderId
        ));
    }

    /**
     * AxiTrace accepted the purchase but marking it sent failed: the pending payload is replaced by
     * {@see DELIVERED} so the sweep marks it sent later instead of sending it again.
     */
    public function markDeliveredPending(int $orderId): void
    {
        $this->db->update(sprintf(
            "UPDATE `%saxitrace_order` SET `pending_payload` = '%s' WHERE `order_id` = %d AND `purchase_sent_at` IS NULL",
            $this->db->prefix(),
            self::DELIVERED,
            $orderId
        ));
    }

    /** Records that the order is not a sale (yet); does nothing once the order was claimed. */
    public function markVoid(int $orderId, \DateTimeImmutable $now): void
    {
        $this->db->update(sprintf(
            "UPDATE `%saxitrace_order` SET `voided_at` = '%s', `updated_at` = '%s' WHERE `order_id` = %d AND `purchase_claimed_at` IS NULL AND `voided_at` IS NULL",
            $this->db->prefix(),
            Time::utc($now),
            Time::utc($now),
            $orderId
        ));
    }

    /**
     * @param array<string, string|null> $row an `axitrace_order` row
     */
    public static function isClaimed(array $row): bool
    {
        return ($row['purchase_claimed_at'] ?? null) !== null && $row['purchase_claimed_at'] !== '';
    }

    /**
     * @param array<string, string|null> $row
     */
    public static function isSent(array $row): bool
    {
        return ($row['purchase_sent_at'] ?? null) !== null && $row['purchase_sent_at'] !== '';
    }

    /**
     * @param array<string, string|null> $row
     */
    public static function isFailed(array $row): bool
    {
        return ($row['purchase_failed_at'] ?? null) !== null && $row['purchase_failed_at'] !== '';
    }

    /**
     * @param array<string, string|null> $row
     */
    public static function isVoid(array $row): bool
    {
        return !self::isClaimed($row) && ($row['voided_at'] ?? null) !== null && $row['voided_at'] !== '';
    }
}
