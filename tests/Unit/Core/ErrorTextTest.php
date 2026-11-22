<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Unit\Core;

use Axitrace\OpenCart\Core\Support\ErrorText;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Axitrace\OpenCart\Core\Support\ErrorText
 */
final class ErrorTextTest extends TestCase
{
    public function testOpenCartDatabaseErrorsLoseTheirSql(): void
    {
        $e = new \Exception("Error: Duplicate entry 'ada@example.com' for key 'email'<br />Error No: 1062<br />INSERT INTO `oc_x` SET a = 'ada@example.com'", 1062);

        self::assertSame('code 1062, Error: Duplicate entry ? for key ?', ErrorText::message($e));
    }

    public function testSqlWithoutTheBreakIsWithheld(): void
    {
        self::assertSame('code 0, database error text withheld', ErrorText::message(new \RuntimeException('SQLSTATE[HY000]: error in SELECT * FROM oc_order WHERE email = x')));
    }

    public function testOrdinaryMessagesAreKeptAndBounded(): void
    {
        self::assertSame('code 0, database gone', ErrorText::message(new \RuntimeException('database gone')));
        self::assertSame(128, strlen(ErrorText::message(new \RuntimeException(str_repeat('a', 300)))));
        self::assertSame('code 0, no message', ErrorText::message(new \RuntimeException('')));
    }
}
