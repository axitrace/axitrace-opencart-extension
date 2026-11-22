<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Adapter;

/**
 * The core's only access to the shop database. Every table name is built from {@see prefix()}
 * (OpenCart's DB_PREFIX); every value is cast or passed through {@see escape()} by the caller.
 */
interface DbGatewayInterface
{
    public function prefix(): string;

    /** Runs a statement that returns no rows; throws when the database reports a failure. */
    public function execute(string $sql): void;

    /**
     * Runs an UPDATE or DELETE and returns the number of rows it changed; throws on failure. The
     * purchase claim relies on it: 0 rows means another request won.
     */
    public function update(string $sql): int;

    /**
     * @return list<array<string, string|null>> rows as the driver returns them (strings or NULL)
     */
    public function select(string $sql): array;

    /** Escapes a value for a single-quoted SQL literal (OpenCart's $db->escape()). */
    public function escape(string $value): string;

    /** The AUTO_INCREMENT id of the last INSERT on this connection. */
    public function lastInsertId(): int;
}
