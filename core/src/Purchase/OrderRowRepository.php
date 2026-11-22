<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Purchase;

use Axitrace\OpenCart\Core\Adapter\DbGatewayInterface;
use Axitrace\OpenCart\Core\Snapshot\SnapshotBuilder;
use Axitrace\OpenCart\Core\Support\Time;

/**
 * Table `axitrace_order`: the extension's record of one OpenCart order (event id, attribution
 * snapshot, purchase ledger, refund state). A new row is NEW: not claimed, not sent, not void.
 */
final class OrderRowRepository
{
    public const REFUND_PARTIAL = 'partially_refunded';
    public const REFUND_FULL = 'refunded';
    public const REFUND_CANCELLED = 'cancelled';

    private DbGatewayInterface $db;

    public function __construct(DbGatewayInterface $db)
    {
        $this->db = $db;
    }

    /**
     * Inserts the row once; a second call for the same order changes nothing (INSERT IGNORE), so a
     * re-run event can never reset a claimed or sent order.
     *
     * @param array<string, mixed>|null $snapshot
     */
    public function insertNew(int $orderId, int $storeId, string $eventId, ?array $snapshot, \DateTimeImmutable $now): void
    {
        $this->db->execute(sprintf(
            'INSERT IGNORE INTO `%saxitrace_order` (`order_id`, `store_id`, `event_id`, `snapshot`, `created_at`, `updated_at`)'
            . " VALUES (%d, %d, '%s', %s, '%s', '%s')",
            $this->db->prefix(),
            $orderId,
            $storeId,
            $this->db->escape($eventId),
            $this->snapshotSql($snapshot),
            Time::utc($now),
            Time::utc($now)
        ));
    }

    /**
     * @return array<string, string|null>|null
     */
    public function find(int $orderId): ?array
    {
        $rows = $this->db->select(sprintf(
            'SELECT * FROM `%saxitrace_order` WHERE `order_id` = %d LIMIT 1',
            $this->db->prefix(),
            $orderId
        ));

        return $rows[0] ?? null;
    }

    /**
     * Replaces the snapshot of an order that was not claimed yet (OpenCart 4 edits the order in the
     * buyer's request when the checkout is confirmed again). Returns whether a row changed.
     *
     * @param array<string, mixed> $snapshot
     */
    public function replaceUnclaimedSnapshot(int $orderId, array $snapshot, \DateTimeImmutable $now): bool
    {
        return $this->db->update(sprintf(
            "UPDATE `%saxitrace_order` SET `snapshot` = %s, `updated_at` = '%s' WHERE `order_id` = %d AND `purchase_claimed_at` IS NULL",
            $this->db->prefix(),
            $this->snapshotSql($snapshot),
            Time::utc($now),
            $orderId
        )) > 0;
    }

    /**
     * Keeps the purchase of a claimed order until it is delivered ({@see PurchaseLedger::markSent()}
     * clears it).
     *
     * @param array<string, mixed> $payload
     */
    public function setPendingPayload(int $orderId, array $payload): void
    {
        $this->db->update(sprintf(
            "UPDATE `%saxitrace_order` SET `pending_payload` = '%s' WHERE `order_id` = %d",
            $this->db->prefix(),
            $this->db->escape((string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)),
            $orderId
        ));
    }

    /**
     * Claims older than the cutoff that never reached SENT, are not failed for good and have no
     * pixel row in the retry queue (a crash, or a queue write that failed): the retry runner
     * recovers them. The exclusions are in SQL, so the limit never fills up with skipped rows.
     *
     * @return list<array<string, string|null>>
     */
    public function staleClaims(\DateTimeImmutable $cutoff, int $limit): array
    {
        return $this->db->select(sprintf(
            "SELECT `order_id`, `store_id`, `event_id`, `pending_payload`, `purchase_claimed_at` FROM `%saxitrace_order` `o`"
            . " WHERE `o`.`purchase_claimed_at` IS NOT NULL AND `o`.`purchase_sent_at` IS NULL AND `o`.`purchase_failed_at` IS NULL AND `o`.`purchase_claimed_at` < '%s'"
            . " AND NOT EXISTS (SELECT 1 FROM `%saxitrace_failed_event` `f` WHERE `f`.`event_id` = `o`.`event_id` AND `f`.`endpoint` = 'pixel')"
            . ' ORDER BY `o`.`purchase_claimed_at` LIMIT %d',
            $this->db->prefix(),
            Time::utc($cutoff),
            $this->db->prefix(),
            max(1, $limit)
        ));
    }

    /** The claim time of the oldest open claim (see {@see staleClaims()}), or null. */
    public function oldestOpenClaim(): ?\DateTimeImmutable
    {
        $rows = $this->db->select(sprintf(
            "SELECT MIN(`o`.`purchase_claimed_at`) AS `claimed` FROM `%saxitrace_order` `o`"
            . ' WHERE `o`.`purchase_claimed_at` IS NOT NULL AND `o`.`purchase_sent_at` IS NULL AND `o`.`purchase_failed_at` IS NULL'
            . " AND NOT EXISTS (SELECT 1 FROM `%saxitrace_failed_event` `f` WHERE `f`.`event_id` = `o`.`event_id` AND `f`.`endpoint` = 'pixel')",
            $this->db->prefix(),
            $this->db->prefix()
        ));
        $claimed = (string) ($rows[0]['claimed'] ?? '');

        return $claimed === '' ? null : Time::fromUtc($claimed);
    }

    public function setRefundState(int $orderId, string $state, \DateTimeImmutable $now): void
    {
        if (!in_array($state, [self::REFUND_PARTIAL, self::REFUND_FULL, self::REFUND_CANCELLED], true)) {
            throw new \InvalidArgumentException(sprintf('Unknown refund state "%s".', $state));
        }
        $this->db->update(sprintf(
            "UPDATE `%saxitrace_order` SET `refund_state` = '%s', `updated_at` = '%s' WHERE `order_id` = %d",
            $this->db->prefix(),
            $state,
            Time::utc($now),
            $orderId
        ));
    }

    /**
     * Retention (A44): rows sent more than the given days ago keep only the consent decision of
     * their snapshot; rows never claimed older than that are deleted when the order is void, gone,
     * or an abandoned checkout (OpenCart's order status 0). A live unpaid order (a bank transfer
     * waiting for its payment) keeps its row, so it is still sent with its attribution when paid.
     * Returns [snapshots blanked, rows deleted].
     *
     * @return array{int, int}
     */
    public function applyRetention(\DateTimeImmutable $now, int $days): array
    {
        $cutoff = Time::utc($now->modify(sprintf('-%d days', $days)));

        $blanked = 0;
        foreach ($this->db->select(sprintf(
            "SELECT `order_id`, `snapshot` FROM `%saxitrace_order` WHERE `purchase_sent_at` IS NOT NULL AND `purchase_sent_at` < '%s' AND `snapshot` IS NOT NULL AND `snapshot` <> '{}' LIMIT 500",
            $this->db->prefix(),
            $cutoff
        )) as $row) {
            $snapshot = SnapshotBuilder::decode($row['snapshot']) ?? [];
            $blanked += $this->db->update(sprintf(
                "UPDATE `%saxitrace_order` SET `snapshot` = %s, `updated_at` = '%s' WHERE `order_id` = %d",
                $this->db->prefix(),
                $this->snapshotSql(SnapshotBuilder::withoutPersonalData($snapshot)),
                Time::utc($now),
                (int) $row['order_id']
            ));
        }

        $deleted = $this->db->update(sprintf(
            "DELETE FROM `%saxitrace_order` WHERE `purchase_claimed_at` IS NULL AND `created_at` < '%s'"
            . ' AND (`voided_at` IS NOT NULL OR NOT EXISTS (SELECT 1 FROM `%sorder` `o` WHERE `o`.`order_id` = `%saxitrace_order`.`order_id` AND `o`.`order_status_id` > 0))',
            $this->db->prefix(),
            $cutoff,
            $this->db->prefix(),
            $this->db->prefix()
        ));

        return [$blanked, $deleted];
    }

    /**
     * @param array<string, mixed>|null $snapshot
     */
    private function snapshotSql(?array $snapshot): string
    {
        return $snapshot === null ? 'NULL' : "'" . $this->db->escape(SnapshotBuilder::encode($snapshot)) . "'";
    }
}
