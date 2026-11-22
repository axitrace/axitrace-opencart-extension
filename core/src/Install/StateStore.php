<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Install;

use Axitrace\OpenCart\Core\Adapter\ClockInterface;
use Axitrace\OpenCart\Core\Adapter\DbGatewayInterface;

/**
 * Runtime state of the extension in the `axitrace_state` table (A11), never in OpenCart settings:
 * OpenCart's editSetting() deletes every key of the code on each save, which would wipe tokens,
 * locks and failures every time the merchant saves the form.
 *
 * Shop-wide values use store id 0 ({@see GLOBAL_STORE}); their names never collide with the
 * per-store names, so the default store's own entries share that id safely.
 */
final class StateStore
{
    public const GLOBAL_STORE = 0;

    /** Shop-wide: token of the cron route (64 hex characters). */
    public const CRON_TOKEN = 'cron_token';
    /** Shop-wide: unix time when the lazy retry trigger runs next. */
    public const RETRY_DUE_AT = 'retry_due_at';
    /** Shop-wide: unix time the retry lock was taken, 0 when free. */
    public const RETRY_LOCK = 'retry_lock';
    /** Shop-wide: unix time of the next daily store domain claim. */
    public const CLAIM_DUE_AT = 'claim_due_at';
    /** Shop-wide: version of the extension tables ({@see SchemaInstaller::SCHEMA_VERSION}). */
    public const SCHEMA_VERSION = 'schema_version';
    /** Shop-wide: failures of the shared retry queue, JSON ({@see \Axitrace\OpenCart\Core\Config\FailureRecorder}). */
    public const QUEUE_FAILURE = 'queue_failure';
    /** Shop-wide: consecutive stale-claim sweep failures, and the Unix time the next sweep may run. */
    public const SWEEP_FAILURES = 'sweep_failures';
    public const SWEEP_RETRY_AT = 'sweep_retry_at';
    /** Shop-wide: Unix time of the last failed schema upgrade attempt (retried at most every 10 min). */
    public const UPGRADE_FAILED_AT = 'upgrade_failed_at';
    /** Per store: failures of the store's orders and settings, JSON. */
    public const LAST_FAILURE = 'last_failure';
    /** Per store: time of the last 2xx from AxiTrace (ISO 8601). */
    public const LAST_SUCCESS_AT = 'last_success_at';
    /** Per store: what the ingestion API said about the secret key (x-axitrace-cost-key). */
    public const COST_KEY_STATE = 'cost_key_state';
    /** Per store: outcome of the last store domain claim, JSON. */
    public const DOMAIN_STATUS = 'domain_status';

    private const MAX_NAME_LENGTH = 64;

    private DbGatewayInterface $db;

    private ClockInterface $clock;

    public function __construct(DbGatewayInterface $db, ClockInterface $clock)
    {
        $this->db = $db;
        $this->clock = $clock;
    }

    public function get(string $name, int $storeId = self::GLOBAL_STORE): ?string
    {
        $rows = $this->db->select(sprintf(
            "SELECT `value` FROM `%saxitrace_state` WHERE `store_id` = %d AND `name` = '%s'",
            $this->db->prefix(),
            $storeId,
            $this->db->escape(self::checkedName($name))
        ));

        return isset($rows[0]) ? (string) $rows[0]['value'] : null;
    }

    public function set(string $name, string $value, int $storeId = self::GLOBAL_STORE): void
    {
        $this->db->execute(sprintf(
            "REPLACE INTO `%saxitrace_state` (`store_id`, `name`, `value`, `updated_at`) VALUES (%d, '%s', '%s', '%s')",
            $this->db->prefix(),
            $storeId,
            $this->db->escape(self::checkedName($name)),
            $this->db->escape($value),
            $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')
        ));
    }

    public function delete(string $name, int $storeId = self::GLOBAL_STORE): void
    {
        $this->db->execute(sprintf(
            "DELETE FROM `%saxitrace_state` WHERE `store_id` = %d AND `name` = '%s'",
            $this->db->prefix(),
            $storeId,
            $this->db->escape(self::checkedName($name))
        ));
    }

    private static function checkedName(string $name): string
    {
        if ($name === '' || strlen($name) > self::MAX_NAME_LENGTH || preg_match('/^[a-z0-9_]+$/', $name) !== 1) {
            throw new \InvalidArgumentException(sprintf('Invalid state name "%s".', $name));
        }

        return $name;
    }
}
