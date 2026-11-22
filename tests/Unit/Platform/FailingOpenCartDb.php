<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Unit\Platform;

/** OpenCart's DB API failing the way its mysqli driver does (the SQL after a <br />). */
final class FailingOpenCartDb
{
    /** @return never */
    public function query(string $sql)
    {
        throw new \Exception('Error: Table is crashed<br />Error No: 145<br />' . $sql, 145);
    }

    public function escape(string $value): string
    {
        return addslashes($value);
    }

    public function countAffected(): int
    {
        return 0;
    }

    public function getLastId(): int
    {
        return 0;
    }
}
