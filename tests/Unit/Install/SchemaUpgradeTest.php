<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Unit\Install;

use Axitrace\OpenCart\Core\Config\FailureRecorder;
use Axitrace\OpenCart\Core\Install\SchemaInstaller;
use Axitrace\OpenCart\Core\Install\SchemaUpgrade;
use Axitrace\OpenCart\Core\Install\StateStore;
use Axitrace\OpenCart\Tests\Support\FakeScheduler;
use Axitrace\OpenCart\Tests\Support\FixedClock;
use Axitrace\OpenCart\Tests\Support\FixedRandom;
use Axitrace\OpenCart\Tests\Support\SpyLogger;
use Axitrace\OpenCart\Tests\Support\SqliteDb;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Axitrace\OpenCart\Core\Install\SchemaUpgrade
 * @covers \Axitrace\OpenCart\Core\Install\SchemaInstaller
 */
final class SchemaUpgradeTest extends TestCase
{
    private SqliteDb $db;

    private FixedClock $clock;

    private StateStore $state;

    private FailureRecorder $failures;

    private SchemaInstaller $schema;

    protected function setUp(): void
    {
        $this->db = new SqliteDb();
        $this->clock = new FixedClock();
        $this->state = new StateStore($this->db, $this->clock);
        $this->failures = new FailureRecorder($this->state, new SpyLogger(), $this->clock);
        $this->schema = new SchemaInstaller($this->db, $this->state, new FixedRandom(), static function (): array {
            return [];
        });
        // Version 1: the tables without the columns version 2 added.
        foreach ($this->schema->createStatements() as $sql) {
            $this->db->pdo->exec(SqliteDb::toSqlite(str_replace(['`pending_payload` MEDIUMTEXT NULL,', '`purchase_failed_at` DATETIME NULL,'], '', $sql)));
        }
        $this->state->set(StateStore::SCHEMA_VERSION, '1');
    }

    public function testUpgradesAVersion1Schema(): void
    {
        self::assertTrue($this->upgrade(new FakeScheduler(false))->maybeUpgrade());

        self::assertFalse($this->schema->needsUpgrade());
        // Throws when a column is missing.
        self::assertSame([], $this->db->select('SELECT `pending_payload`, `purchase_failed_at` FROM `oc_axitrace_order` LIMIT 1'));
        self::assertFalse($this->upgrade(new FakeScheduler(false))->maybeUpgrade(), 'current: one state read, nothing else');
    }

    public function testRunsAfterTheResponseWhenTheServerCanFinishItFirst(): void
    {
        $scheduler = new FakeScheduler(true);
        self::assertTrue($this->upgrade($scheduler)->maybeUpgrade());
        self::assertTrue($this->schema->needsUpgrade(), 'not during the request');

        $scheduler->runAll();
        self::assertFalse($this->schema->needsUpgrade());
    }

    public function testAColumnAnotherRequestAddedMeanwhileIsNoFailure(): void
    {
        $this->db->pdo->exec('ALTER TABLE `oc_axitrace_order` ADD COLUMN `pending_payload` MEDIUMTEXT NULL');

        $this->upgrade(new FakeScheduler(false))->maybeUpgrade();

        self::assertFalse($this->schema->needsUpgrade());
        self::assertSame([], $this->failures->allWithGlobal(0));
    }

    public function testAFailedUpgradeIsRecordedAndRetriedAtMostEveryTenMinutes(): void
    {
        $this->db->failOn = 'ALTER TABLE';
        $upgrade = $this->upgrade(new FakeScheduler(false));

        self::assertTrue($upgrade->maybeUpgrade());
        self::assertSame(SchemaUpgrade::FAILURE_CODE, $this->failures->allWithGlobal(0)[0]['code']);
        self::assertStringNotContainsString('ALTER', $this->failures->allWithGlobal(0)[0]['message']);

        $this->clock->advance(SchemaUpgrade::RETRY_SECONDS - 1);
        self::assertFalse($upgrade->maybeUpgrade(), 'throttled');

        $this->db->failOn = '';
        $this->clock->advance(2);
        self::assertTrue($upgrade->maybeUpgrade());
        self::assertFalse($this->schema->needsUpgrade());
        self::assertSame([], $this->failures->allWithGlobal(0), 'the success clears the record');
        self::assertNull($this->state->get(StateStore::UPGRADE_FAILED_AT));
    }

    private function upgrade(FakeScheduler $scheduler): SchemaUpgrade
    {
        return new SchemaUpgrade($this->schema, $this->state, $this->failures, $this->clock, $scheduler);
    }
}
