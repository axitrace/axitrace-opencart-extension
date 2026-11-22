<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Support;

use Axitrace\OpenCart\Core\Adapter\DbGatewayInterface;
use Axitrace\OpenCart\Core\Install\SchemaInstaller;

/**
 * A real SQL engine for behaviour tests: the core's statements run against in-memory SQLite.
 * The installer's MySQL DDL is translated by {@see createSchema()} (AUTO_INCREMENT, index clauses
 * and table options are MySQL-only), which also proves every create statement is well formed.
 */
final class SqliteDb implements DbGatewayInterface
{
    private \PDO $pdo;

    private string $prefix;

    /** @var list<string> */
    public array $statements = [];

    public function __construct(string $prefix = 'oc_')
    {
        $this->pdo = new \PDO('sqlite::memory:');
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);
        $this->prefix = $prefix;
    }

    public static function withSchema(string $prefix = 'oc_'): self
    {
        $db = new self($prefix);
        $installer = new SchemaInstaller($db, new \Axitrace\OpenCart\Core\Install\StateStore($db, new FixedClock()), new FixedRandom(), static function (): array {
            return [];
        });
        $db->createSchema($installer->createStatements());

        return $db;
    }

    /**
     * @param list<string> $mysqlStatements
     */
    public function createSchema(array $mysqlStatements): void
    {
        foreach ($mysqlStatements as $sql) {
            $this->pdo->exec(self::toSqlite($sql));
        }
    }

    public static function toSqlite(string $sql): string
    {
        $sql = (string) preg_replace('/^INSERT IGNORE INTO/', 'INSERT OR IGNORE INTO', $sql);
        $sql = (string) preg_replace('/\s*ENGINE=\w+.*$/s', '', $sql);
        if (strpos($sql, 'AUTO_INCREMENT') !== false) {
            $sql = (string) preg_replace('/`(\w+)` INT UNSIGNED NOT NULL AUTO_INCREMENT/', '`$1` INTEGER PRIMARY KEY AUTOINCREMENT', $sql);
            $sql = (string) preg_replace('/,PRIMARY KEY \(`\w+`\)/', '', $sql);
        }
        $sql = (string) preg_replace('/UNIQUE KEY `\w+` (\([^)]*\))/', 'UNIQUE $1', $sql);
        $sql = (string) preg_replace('/,KEY `\w+` \([^)]*\)/', '', $sql);

        return $sql;
    }

    public function prefix(): string
    {
        return $this->prefix;
    }

    public function execute(string $sql): void
    {
        $this->statements[] = $sql;
        $this->pdo->exec(self::toSqlite($sql));
    }

    public function update(string $sql): int
    {
        $this->statements[] = $sql;

        return (int) $this->pdo->exec(self::toSqlite($sql));
    }

    public function select(string $sql): array
    {
        $this->statements[] = $sql;
        $statement = $this->pdo->query($sql);
        if ($statement === false) {
            throw new \RuntimeException('Query failed: ' . $sql);
        }

        $fetched = $statement->fetchAll();
        if (!is_array($fetched)) {
            throw new \RuntimeException('Fetch failed: ' . $sql);
        }

        $rows = [];
        foreach ($fetched as $row) {
            $rows[] = array_map(static function ($value): ?string {
                return $value === null ? null : (string) $value;
            }, $row);
        }

        return $rows;
    }

    public function escape(string $value): string
    {
        return str_replace("'", "''", $value);
    }

    public function lastInsertId(): int
    {
        return (int) $this->pdo->lastInsertId();
    }

    public function tableExists(string $table): bool
    {
        return $this->select(sprintf("SELECT name FROM sqlite_master WHERE type = 'table' AND name = '%s'", $this->escape($table))) !== [];
    }
}
