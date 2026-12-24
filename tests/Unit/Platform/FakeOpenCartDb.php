<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Unit\Platform;

/** OpenCart's DB API (query, escape, countAffected, getLastId) on in-memory SQLite. */
final class FakeOpenCartDb
{
    private \PDO $pdo;

    private int $affected = 0;

    public function __construct()
    {
        $this->pdo = new \PDO('sqlite::memory:');
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('CREATE TABLE oc_setting (setting_id INTEGER PRIMARY KEY AUTOINCREMENT, store_id INT, code TEXT, `key` TEXT, value TEXT, serialized INT DEFAULT 0)');
        $this->pdo->exec('CREATE TABLE oc_store (store_id INT, name TEXT, url TEXT, `ssl` TEXT)');
        $this->pdo->exec("INSERT INTO oc_setting (store_id, code, `key`, value, serialized) VALUES (0, 'config', 'config_processing_status', '[\"5\",\"1\"]', 1)");
        $this->pdo->exec("INSERT INTO oc_store VALUES (3, 'Two', 'http://two.example.com/', '')");
    }

    /**
     * @return object|true
     */
    public function query(string $sql)
    {
        $sql = (string) preg_replace('/^INSERT INTO `oc_setting` SET (.*)$/', 'INSERT INTO `oc_setting` $1', $sql);
        if (preg_match('/^INSERT INTO `oc_setting` `store_id` = (\d+), `code` = \'([^\']*)\', `key` = \'([^\']*)\', `value` = \'([^\']*)\', `serialized` = 0$/', $sql, $m) === 1) {
            $statement = $this->pdo->prepare('INSERT INTO oc_setting (store_id, code, `key`, value, serialized) VALUES (?, ?, ?, ?, 0)');
            $statement->execute([(int) $m[1], $m[2], $m[3], $m[4]]);
            $this->affected = 1;

            return true;
        }
        $sql = \Axitrace\OpenCart\Tests\Support\SqliteDb::toSqlite($sql);
        if (stripos($sql, 'SELECT') === 0) {
            $statement = $this->pdo->query($sql);
            $rows = $statement !== false ? $statement->fetchAll(\PDO::FETCH_ASSOC) : [];
            $rows = is_array($rows) ? $rows : [];

            return (object) ['rows' => $rows, 'row' => $rows[0] ?? [], 'num_rows' => count($rows)];
        }
        $this->affected = (int) $this->pdo->exec($sql);

        return true;
    }

    /** OpenCart's event table; only OpenCart 4 has a description, which must be given. */
    public function createEventTable(bool $openCart4): void
    {
        $this->pdo->exec('CREATE TABLE oc_event (event_id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT NOT NULL, ' . ($openCart4 ? 'description TEXT NOT NULL, ' : '') . '`trigger` TEXT NOT NULL, action TEXT NOT NULL, status INT NOT NULL, sort_order INT NOT NULL)');
    }

    /**
     * The extension's tables as version 1 created them (before pending_payload and purchase_failed_at).
     *
     * @param list<string> $createStatements SchemaInstaller::createStatements()
     */
    public function installVersion1(array $createStatements): void
    {
        foreach ($createStatements as $sql) {
            $sql = str_replace(['`pending_payload` MEDIUMTEXT NULL,', '`purchase_failed_at` DATETIME NULL,'], '', $sql);
            $this->pdo->exec(\Axitrace\OpenCart\Tests\Support\SqliteDb::toSqlite($sql));
        }
        $this->pdo->exec("INSERT INTO oc_axitrace_state (store_id, name, value, updated_at) VALUES (0, 'schema_version', '1', '2026-11-01 00:00:00')");
    }

    public function hasColumn(string $table, string $column): bool
    {
        foreach ($this->pdo->query('PRAGMA table_info(' . $table . ')') ?: [] as $row) {
            if (is_array($row) && ($row['name'] ?? null) === $column) {
                return true;
            }
        }

        return false;
    }

    public function escape(string $value): string
    {
        return str_replace("'", "''", $value);
    }

    public function countAffected(): int
    {
        return $this->affected;
    }

    public function getLastId(): int
    {
        return (int) $this->pdo->lastInsertId();
    }
}
