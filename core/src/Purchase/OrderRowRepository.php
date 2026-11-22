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
     * their snapshot; rows never claimed (abandoned checkouts, void orders) older than that are
     * deleted. Returns [snapshots blanked, rows deleted].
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
            "DELETE FROM `%saxitrace_order` WHERE `purchase_claimed_at` IS NULL AND `created_at` < '%s'",
            $this->db->prefix(),
            $cutoff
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
