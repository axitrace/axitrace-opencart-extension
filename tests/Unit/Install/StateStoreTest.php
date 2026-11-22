<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Unit\Install;

use Axitrace\OpenCart\Core\Install\StateStore;
use Axitrace\OpenCart\Tests\Support\FixedClock;
use Axitrace\OpenCart\Tests\Support\SqliteDb;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Axitrace\OpenCart\Core\Install\StateStore
 */
final class StateStoreTest extends TestCase
{
    public function testSetGetReplaceDelete(): void
    {
        $store = new StateStore(SqliteDb::withSchema(), new FixedClock());

        self::assertNull($store->get(StateStore::LAST_SUCCESS_AT, 1));
        $store->set(StateStore::LAST_SUCCESS_AT, 'first', 1);
        $store->set(StateStore::LAST_SUCCESS_AT, 'second', 1);
        $store->set(StateStore::LAST_SUCCESS_AT, 'other store', 2);

        self::assertSame('second', $store->get(StateStore::LAST_SUCCESS_AT, 1));
        self::assertSame('other store', $store->get(StateStore::LAST_SUCCESS_AT, 2));

        $store->delete(StateStore::LAST_SUCCESS_AT, 1);
        self::assertNull($store->get(StateStore::LAST_SUCCESS_AT, 1));
        self::assertSame('other store', $store->get(StateStore::LAST_SUCCESS_AT, 2));
    }

    public function testValuesAreStoredVerbatim(): void
    {
        $store = new StateStore(SqliteDb::withSchema(), new FixedClock());
        $value = "{\"message\":\"it's <b>quoted</b> \\\\ and 'escaped'\"}";

        $store->set(StateStore::DOMAIN_STATUS, $value, 0);

        self::assertSame($value, $store->get(StateStore::DOMAIN_STATUS, 0));
    }

    public function testEveryStatementUsesThePrefixAndUtcTime(): void
    {
        $db = SqliteDb::withSchema('shop_');
        $store = new StateStore($db, new FixedClock('2026-11-22T12:00:00+02:00'));
        $store->set(StateStore::CRON_TOKEN, 'abc');
        $store->get(StateStore::CRON_TOKEN);
        $store->delete(StateStore::CRON_TOKEN);

        foreach ($db->statements as $sql) {
            self::assertStringContainsString('`shop_axitrace_state`', $sql);
        }
        self::assertStringContainsString("'2026-11-22 10:00:00'", $db->statements[0]);
    }

    public function testRefusesAnUnsafeName(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new StateStore(SqliteDb::withSchema(), new FixedClock()))->get("x' OR 1=1 --");
    }
}
