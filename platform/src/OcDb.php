<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Platform;

use Axitrace\OpenCart\Core\Adapter\DbGatewayInterface;

/**
 * DbGatewayInterface on OpenCart's `db` registry object (query, escape, countAffected, getLastId on
 * both branches). Table names come from DB_PREFIX.
 */
final class OcDb implements DbGatewayInterface
{
    /** @var object OpenCart DB */
    private $db;

    private string $prefix;

    /**
     * @param object $db OpenCart's `db` registry object
     */
    public function __construct($db, string $prefix)
    {
        $this->db = $db;
        $this->prefix = $prefix;
    }

    public function prefix(): string
    {
        return $this->prefix;
    }

    public function execute(string $sql): void
    {
        $this->db->query($sql);
    }

    public function update(string $sql): int
    {
        $this->db->query($sql);

        return (int) $this->db->countAffected();
    }

    public function select(string $sql): array
    {
        $result = $this->db->query($sql);
        $rows = [];
        if (is_object($result) && isset($result->rows) && is_array($result->rows)) {
            foreach ($result->rows as $row) {
                $clean = [];
                foreach ((array) $row as $key => $value) {
                    $clean[(string) $key] = $value === null ? null : (string) $value;
                }
                $rows[] = $clean;
            }
        }

        return $rows;
    }

    public function escape(string $value): string
    {
        return (string) $this->db->escape($value);
    }

    public function lastInsertId(): int
    {
        return (int) $this->db->getLastId();
    }
}
