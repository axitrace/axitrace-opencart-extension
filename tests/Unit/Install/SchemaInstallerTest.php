<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Unit\Install;

use Axitrace\OpenCart\Core\Install\InstallRefusedException;
use Axitrace\OpenCart\Core\Install\Requirements;
use Axitrace\OpenCart\Core\Install\SchemaInstaller;
use Axitrace\OpenCart\Core\Install\StateStore;
use Axitrace\OpenCart\Tests\Support\FixedClock;
use Axitrace\OpenCart\Tests\Support\FixedRandom;
use Axitrace\OpenCart\Tests\Support\RecordingDb;
use Axitrace\OpenCart\Tests\Support\SqliteDb;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Axitrace\OpenCart\Core\Install\SchemaInstaller
 * @covers \Axitrace\OpenCart\Core\Install\InstallRefusedException
 */
final class SchemaInstallerTest extends TestCase
{
    public function testEveryTableNameCarriesThePrefix(): void
    {
        $installer = self::installer(new RecordingDb('shop7_'));

        $statements = array_merge($installer->createStatements(), $installer->dropStatements());
        self::assertCount(10, $statements);
        foreach ($statements as $sql) {
            if (preg_match('/^(?:CREATE TABLE IF NOT EXISTS|DROP TABLE IF EXISTS) `([a-z0-9_]+)`/', $sql, $m) !== 1) {
                self::fail('Unexpected statement: ' . $sql);
            }
            self::assertStringStartsWith('shop7_axitrace_', $m[1]);
        }
    }

    public function testCreatesTheFiveTablesOfTheDataLayer(): void
    {
        $installer = self::installer(new RecordingDb());
        $created = [];
        foreach ($installer->createStatements() as $sql) {
            if (preg_match('/`oc_(axitrace_[a-z_]+)`/', $sql, $m) !== 1) {
                self::fail('No prefixed table in: ' . $sql);
            }
            $created[] = $m[1];
            self::assertStringContainsString('ENGINE=InnoDB DEFAULT CHARSET=utf8mb4', $sql);
        }

        self::assertSame(SchemaInstaller::TABLES, $created);
        self::assertSame(['axitrace_order', 'axitrace_refund', 'axitrace_failed_event', 'axitrace_product_cost', 'axitrace_state'], $created);
    }

    public function testTheRefundIdIsUniqueAndTheQueueIsIndexedByDueTime(): void
    {
        $sql = implode("\n", self::installer(new RecordingDb())->createStatements());

        self::assertStringContainsString('UNIQUE KEY `uniq_axitrace_refund_refund_id` (`refund_id`)', $sql);
        self::assertStringContainsString('KEY `idx_axitrace_failed_event_due` (`status`, `next_attempt_at`)', $sql);
        self::assertStringContainsString('PRIMARY KEY (`product_id`, `option_value_id`)', $sql);
        self::assertStringContainsString('PRIMARY KEY (`store_id`, `name`)', $sql);
        self::assertStringContainsString('`refund_id` VARCHAR(96) NOT NULL', $sql);
        self::assertStringContainsString('`event_id` CHAR(36) NULL', $sql);
    }

    public function testInstallCreatesTablesCronTokenAndSchemaVersion(): void
    {
        $db = new SqliteDb('oc_');
        $installer = self::installer($db);
        $db->createSchema([$installer->createStatements()[4]]);

        $installer->install();

        foreach (SchemaInstaller::TABLES as $table) {
            self::assertTrue($db->tableExists('oc_' . $table), $table);
        }
        $state = new StateStore($db, new FixedClock());
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', (string) $state->get(StateStore::CRON_TOKEN));
        self::assertSame((string) SchemaInstaller::SCHEMA_VERSION, $state->get(StateStore::SCHEMA_VERSION));
        self::assertFalse($installer->needsUpgrade());
    }

    public function testReinstallKeepsTheCronToken(): void
    {
        $db = SqliteDb::withSchema();
        $installer = self::installer($db);
        $installer->install();
        $state = new StateStore($db, new FixedClock());
        $token = $state->get(StateStore::CRON_TOKEN);

        self::installer($db)->install();

        self::assertSame($token, $state->get(StateStore::CRON_TOKEN));
    }

    public function testInstallRefusesBeforeAnyStatementWhenARequirementIsUnmet(): void
    {
        $db = new RecordingDb();
        $unmet = [Requirements::ERROR_CURL => []];
        $installer = new SchemaInstaller($db, new StateStore($db, new FixedClock()), new FixedRandom(), static function () use ($unmet): array {
            return $unmet;
        });

        try {
            $installer->install();
            self::fail('install() must refuse');
        } catch (InstallRefusedException $e) {
            self::assertSame($unmet, $e->unmet());
            self::assertStringContainsString('error_curl_missing', $e->getMessage());
        }
        self::assertSame([], $db->statements);
    }

    public function testAnOlderSchemaVersionNeedsTheUpgrade(): void
    {
        $db = SqliteDb::withSchema();
        $state = new StateStore($db, new FixedClock());
        $installer = self::installer($db);
        self::assertTrue($installer->needsUpgrade(), 'never installed');

        $state->set(StateStore::SCHEMA_VERSION, '0');
        self::assertTrue($installer->needsUpgrade());

        self::assertSame([], $installer->upgrade());
        self::assertFalse($installer->needsUpgrade());
    }

    public function testUninstallDropsEveryTable(): void
    {
        $db = SqliteDb::withSchema();
        $installer = self::installer($db);
        $installer->install();

        $installer->uninstall();

        foreach (SchemaInstaller::TABLES as $table) {
            self::assertFalse($db->tableExists('oc_' . $table), $table);
        }
    }

    private static function installer(\Axitrace\OpenCart\Core\Adapter\DbGatewayInterface $db): SchemaInstaller
    {
        return new SchemaInstaller($db, new StateStore($db, new FixedClock()), new FixedRandom(), static function (): array {
            return [];
        });
    }
}
