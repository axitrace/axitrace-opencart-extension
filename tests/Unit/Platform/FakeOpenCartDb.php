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
        if (stripos($sql, 'SELECT') === 0) {
            $statement = $this->pdo->query($sql);
            $rows = $statement !== false ? $statement->fetchAll(\PDO::FETCH_ASSOC) : [];
            $rows = is_array($rows) ? $rows : [];

            return (object) ['rows' => $rows, 'row' => $rows[0] ?? [], 'num_rows' => count($rows)];
        }
        $this->affected = (int) $this->pdo->exec($sql);

        return true;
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
