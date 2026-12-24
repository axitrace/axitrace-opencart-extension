<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Install;

use Axitrace\OpenCart\Core\Adapter\DbGatewayInterface;
use Axitrace\OpenCart\Core\Adapter\SecureRandomInterface;

/**
 * Creates, upgrades and drops the extension's five tables in the shop database. Every statement is
 * idempotent (CREATE TABLE IF NOT EXISTS / DROP TABLE IF EXISTS) and every table name carries the
 * shop's DB_PREFIX ({@see DbGatewayInterface::prefix()}).
 *
 * - `axitrace_order`: one row per order seen at placement (attribution snapshot, event id) and the
 *   purchase ledger (claim, sent, void, refund state); `pending_payload` keeps a claimed purchase
 *   until it is delivered, so a claim whose queue write failed can still be recovered;
 *   `purchase_failed_at` marks a purchase AxiTrace refused or that was given up (terminal).
 * - `axitrace_refund`: refunds and cancellations sent per order, UNIQUE refund id.
 * - `axitrace_failed_event`: the retry queue.
 * - `axitrace_product_cost`: the extension's own cost price (D3), product level at option value 0.
 * - `axitrace_state`: runtime state ({@see StateStore}).
 */
final class SchemaInstaller
{
    /**
     * Bumped with every change of {@see createStatements()} or {@see addedColumns()}, and with every
     * event added to the extension (version 3: the search page), so that updated shops register it.
     */
    public const SCHEMA_VERSION = 3;

    public const TABLES = [
        'axitrace_order',
        'axitrace_refund',
        'axitrace_failed_event',
        'axitrace_product_cost',
        'axitrace_state',
    ];

    private const TABLE_OPTIONS = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    private DbGatewayInterface $db;

    private StateStore $state;

    private SecureRandomInterface $random;

    /** @var callable(): array<string, array<string, string>> */
    private $requirements;

    /** @var callable(): void */
    private $registerEvents;

    /**
     * @param callable(): array<string, array<string, string>>|null $requirements unmet requirements;
     *                                                                     {@see Requirements::unmetHere()} by default
     * @param callable(): void|null                                 $registerEvents registers the events an updated extension added
     */
    public function __construct(DbGatewayInterface $db, StateStore $state, SecureRandomInterface $random, ?callable $requirements = null, ?callable $registerEvents = null)
    {
        $this->db = $db;
        $this->state = $state;
        $this->random = $random;
        $this->requirements = $requirements ?? static function (): array {
            return Requirements::unmetHere();
        };
        $this->registerEvents = $registerEvents ?? static function (): void {
        };
    }

    /**
     * Creates the tables, then the cron token and the schema version when they are missing.
     *
     * @throws InstallRefusedException before any statement when PHP, curl or openssl is missing
     */
    public function install(): void
    {
        $unmet = ($this->requirements)();
        if ($unmet !== []) {
            throw new InstallRefusedException($unmet);
        }

        $this->createTables();
        $this->addMissingColumns();
        $this->finish();
    }

    /** True when the stored schema version is lower than this release's (admin page load runs {@see upgrade()}). */
    public function needsUpgrade(): bool
    {
        return (int) $this->state->get(StateStore::SCHEMA_VERSION) < self::SCHEMA_VERSION;
    }

    /**
     * Creates missing tables, adds missing columns and registers missing events, then records the version. Never
     * drops, renames or rewrites anything, so the claim and sent flags of existing orders stay.
     *
     * @return list<string> the columns added, as table.column
     */
    public function upgrade(): array
    {
        $unmet = ($this->requirements)();
        if ($unmet !== []) {
            throw new InstallRefusedException($unmet);
        }

        $this->createTables();
        $added = $this->addMissingColumns();
        ($this->registerEvents)();
        // Recorded last: an upgrade interrupted half way runs again at the next request.
        $this->finish();

        return $added;
    }

    private function createTables(): void
    {
        foreach ($this->createStatements() as $sql) {
            $this->db->execute($sql);
        }
    }

    /**
     * @return list<string> the columns added, as table.column
     */
    private function addMissingColumns(): array
    {
        $added = [];
        foreach (self::addedColumns() as $table => $columns) {
            foreach ($columns as $column => $definition) {
                if ($this->columnExists($table, $column)) {
                    continue;
                }
                try {
                    $this->db->execute(sprintf('ALTER TABLE `%s%s` ADD COLUMN `%s` %s', $this->db->prefix(), $table, $column, $definition));
                } catch (\Throwable $e) {
                    // Another request added it meanwhile (MySQL 1060 "Duplicate column name"): done.
                    if ($this->columnExists($table, $column)) {
                        continue;
                    }

                    throw $e;
                }
                $added[] = $table . '.' . $column;
            }
        }

        return $added;
    }

    /**
     * Portable: selecting a missing column fails on MySQL and on the SQLite test engine alike.
     * Asked again after a failed ALTER (another request may have added the column meanwhile).
     *
     * @phpstan-impure
     */
    private function columnExists(string $table, string $column): bool
    {
        try {
            $this->db->select(sprintf('SELECT `%s` FROM `%s%s` LIMIT 1', $column, $this->db->prefix(), $table));

            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function finish(): void
    {
        if ((string) $this->state->get(StateStore::CRON_TOKEN) === '') {
            $this->state->set(StateStore::CRON_TOKEN, bin2hex($this->random->bytes(32)));
        }
        $this->state->set(StateStore::SCHEMA_VERSION, (string) self::SCHEMA_VERSION);
    }

    /**
     * Columns added after a table was first released; {@see upgrade()} adds the missing ones
     * (CREATE TABLE IF NOT EXISTS leaves an existing table as it is). Never drops or rewrites. A
     * change here bumps {@see SCHEMA_VERSION}.
     *
     * @return array<string, array<string, string>> table => column => definition
     */
    public static function addedColumns(): array
    {
        return [
            // Version 2: the claimed purchase until delivered, and the terminal failure marker.
            'axitrace_order' => [
                'pending_payload' => 'MEDIUMTEXT NULL',
                'purchase_failed_at' => 'DATETIME NULL',
            ],
        ];
    }

    /** Drops the five tables (the runtime state, cron token included, goes with them). */
    public function uninstall(): void
    {
        foreach ($this->dropStatements() as $sql) {
            $this->db->execute($sql);
        }
    }

    /**
     * @return list<string>
     */
    public function createStatements(): array
    {
        $p = $this->db->prefix();

        return [
            'CREATE TABLE IF NOT EXISTS `' . $p . 'axitrace_order` ('
                . '`order_id` INT UNSIGNED NOT NULL,'
                . '`store_id` INT UNSIGNED NOT NULL DEFAULT 0,'
                . '`event_id` CHAR(36) NULL,'
                . '`send_trigger` VARCHAR(16) NULL,'
                . '`snapshot` MEDIUMTEXT NULL,'
                . '`purchase_claimed_at` DATETIME NULL,'
                . '`purchase_sent_at` DATETIME NULL,'
                . '`voided_at` DATETIME NULL,'
                . '`refund_state` VARCHAR(32) NULL,'
                . '`pending_payload` MEDIUMTEXT NULL,'
                . '`purchase_failed_at` DATETIME NULL,'
                . '`created_at` DATETIME NOT NULL,'
                . '`updated_at` DATETIME NOT NULL,'
                . 'PRIMARY KEY (`order_id`),'
                . 'KEY `idx_axitrace_order_store` (`store_id`),'
                . 'KEY `idx_axitrace_order_created` (`created_at`)'
                . ')' . self::TABLE_OPTIONS,
            'CREATE TABLE IF NOT EXISTS `' . $p . 'axitrace_refund` ('
                . '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT,'
                . '`order_id` INT UNSIGNED NOT NULL,'
                . '`refund_id` VARCHAR(96) NOT NULL,'
                . '`kind` VARCHAR(8) NOT NULL,'
                . '`amount` DECIMAL(20,6) NOT NULL,'
                . '`currency` CHAR(3) NOT NULL,'
                . '`sent_at` DATETIME NULL,'
                . 'PRIMARY KEY (`id`),'
                . 'UNIQUE KEY `uniq_axitrace_refund_refund_id` (`refund_id`),'
                . 'KEY `idx_axitrace_refund_order` (`order_id`)'
                . ')' . self::TABLE_OPTIONS,
            'CREATE TABLE IF NOT EXISTS `' . $p . 'axitrace_failed_event` ('
                . '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT,'
                . '`event_id` VARCHAR(64) NOT NULL,'
                . '`endpoint` VARCHAR(16) NOT NULL,'
                . '`store_id` INT UNSIGNED NOT NULL DEFAULT 0,'
                . '`payload` MEDIUMTEXT NOT NULL,'
                . '`attempts` INT UNSIGNED NOT NULL DEFAULT 0,'
                . '`next_attempt_at` DATETIME NOT NULL,'
                . '`last_error` VARCHAR(512) NULL,'
                . "`status` VARCHAR(8) NOT NULL DEFAULT 'queued',"
                . '`created_at` DATETIME NOT NULL,'
                . 'PRIMARY KEY (`id`),'
                . 'KEY `idx_axitrace_failed_event_due` (`status`, `next_attempt_at`)'
                . ')' . self::TABLE_OPTIONS,
            'CREATE TABLE IF NOT EXISTS `' . $p . 'axitrace_product_cost` ('
                . '`product_id` INT UNSIGNED NOT NULL,'
                . '`option_value_id` INT UNSIGNED NOT NULL DEFAULT 0,'
                . '`cost` DECIMAL(15,4) NOT NULL,'
                . 'PRIMARY KEY (`product_id`, `option_value_id`)'
                . ')' . self::TABLE_OPTIONS,
            'CREATE TABLE IF NOT EXISTS `' . $p . 'axitrace_state` ('
                . '`store_id` INT UNSIGNED NOT NULL DEFAULT 0,'
                . '`name` VARCHAR(64) NOT NULL,'
                . '`value` MEDIUMTEXT NOT NULL,'
                . '`updated_at` DATETIME NOT NULL,'
                . 'PRIMARY KEY (`store_id`, `name`)'
                . ')' . self::TABLE_OPTIONS,
        ];
    }

    /**
     * @return list<string>
     */
    public function dropStatements(): array
    {
        $p = $this->db->prefix();

        return array_map(static function (string $table) use ($p): string {
            return 'DROP TABLE IF EXISTS `' . $p . $table . '`';
        }, self::TABLES);
    }
}
