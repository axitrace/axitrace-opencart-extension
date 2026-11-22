<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Retry;

use Axitrace\OpenCart\Core\Adapter\DbGatewayInterface;
use Axitrace\OpenCart\Core\Install\StateStore;

/**
 * One retry run at a time across all PHP processes: an atomic UPDATE of the shop-wide `retry_lock`
 * state row (value = Unix time the lock was taken). The UPDATE only matches when the lock is free
 * or older than {@see TTL_SECONDS} (a run that died without releasing it), so exactly one of
 * several concurrent requests changes the row and wins.
 */
final class RetryLock
{
    public const TTL_SECONDS = 120;

    private DbGatewayInterface $db;

    private StateStore $state;

    public function __construct(DbGatewayInterface $db, StateStore $state)
    {
        $this->db = $db;
        $this->state = $state;
    }

    public function acquire(\DateTimeImmutable $now): bool
    {
        if ($this->state->get(StateStore::RETRY_LOCK) === null) {
            $this->state->set(StateStore::RETRY_LOCK, '0');
        }

        $timestamp = $now->getTimestamp();

        return $this->db->update(sprintf(
            "UPDATE `%saxitrace_state` SET `value` = '%d' WHERE `store_id` = %d AND `name` = '%s' AND (`value` + 0) < %d",
            $this->db->prefix(),
            $timestamp,
            StateStore::GLOBAL_STORE,
            StateStore::RETRY_LOCK,
            $timestamp - self::TTL_SECONDS
        )) === 1;
    }

    public function release(): void
    {
        $this->db->update(sprintf(
            "UPDATE `%saxitrace_state` SET `value` = '0' WHERE `store_id` = %d AND `name` = '%s'",
            $this->db->prefix(),
            StateStore::GLOBAL_STORE,
            StateStore::RETRY_LOCK
        ));
    }
}
