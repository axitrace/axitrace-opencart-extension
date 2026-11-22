<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Unit\Admin;

use Axitrace\OpenCart\Core\Adapter\HttpResponse;
use Axitrace\OpenCart\Core\Admin\DeliveryLog;
use Axitrace\OpenCart\Core\Admin\HealthPanel;
use Axitrace\OpenCart\Core\Admin\OtherTagsDetector;
use Axitrace\OpenCart\Core\Config\DeliveryHealth;
use Axitrace\OpenCart\Core\Domain\StoreDomainStatus;
use Axitrace\OpenCart\Core\Install\SchemaInstaller;
use Axitrace\OpenCart\Core\Install\StateStore;
use Axitrace\OpenCart\Core\Install\Uninstaller;
use Axitrace\OpenCart\Core\Normalizer\PlatformInfo;
use Axitrace\OpenCart\Tests\Support\EchoTranslator;
use Axitrace\OpenCart\Tests\Support\FakeEnvironment;
use Axitrace\OpenCart\Tests\Support\FixedRandom;
use Axitrace\OpenCart\Tests\Support\OcFixtures;
use Axitrace\OpenCart\Tests\Support\Pipeline;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Axitrace\OpenCart\Core\Admin\HealthPanel
 * @covers \Axitrace\OpenCart\Core\Admin\DeliveryLog
 * @covers \Axitrace\OpenCart\Core\Admin\OtherTagsDetector
 * @covers \Axitrace\OpenCart\Core\Install\Uninstaller
 * @covers \Axitrace\OpenCart\Core\Config\DeliveryHealth
 */
final class AdminPanelsTest extends TestCase
{
    public function testHealthPanelOfAHealthyStore(): void
    {
        $p = (new Pipeline(true))->enable();
        $p->orders->add(OcFixtures::order('4.1.0.4', 'a-cod-order'));
        $p->http->willAnswer(new HttpResponse(202, ['X-AxiTrace-Cost-Key' => 'accepted']));
        $p->purchases->onHistory(1, 1);

        $rows = $this->panel($p)->rows(0, $p->credentials->endpoints(0), $p->credentials->secretKey(0), true, new StoreDomainStatus(1, [['host' => 'shop.example.com', 'status' => 'verified', 'reason' => null, 'browser_events_rejected' => false]], null));

        $byLabel = array_column($rows, null, 'label');
        self::assertSame('https://stat.axitrace.com', $byLabel['health_endpoint']['value']);
        self::assertSame('ok', $byLabel['health_last_success']['state']);
        self::assertSame('health_none', $byLabel['health_last_failure']['value']);
        self::assertSame('health_costs_accepted', $byLabel['health_costs']['value']);
        self::assertSame('health_cookie_policy_active', $byLabel['health_cookie_policy']['value']);
        self::assertSame('health_domain_verified{hosts=shop.example.com}', $byLabel['health_domain']['value']);
        self::assertSame('health_versions_value{extension=0.1.0,opencart=4.1.0.4,php=8.3.0}', $byLabel['health_versions']['value']);
        foreach ($rows as $row) {
            self::assertContains(explode('{', $row['label'])[0], HealthPanel::MESSAGE_KEYS);
        }
    }

    public function testHealthPanelShowsTheDevOverrideAndProblems(): void
    {
        $p = (new Pipeline())->enable(0, Pipeline::PK, '');
        $p->failures->record('delivery_failed', 'timeout', 0);
        $p->environment = new FakeEnvironment(true, ['AXITRACE_DEV_API_BASE_URL' => 'http://axi-e2e-oc-ingestion:8080']);
        $endpoints = (new \Axitrace\OpenCart\Core\Config\EndpointResolver($p->environment, new \Axitrace\OpenCart\Core\Config\TrackingDomainPolicy(new \Axitrace\OpenCart\Tests\Support\FakeHostResolver())))->resolve('stat.axitrace.com');

        $rows = array_column($this->panel($p)->rows(0, $endpoints, $p->credentials->secretKey(0), null, new StoreDomainStatus(1, [], StoreDomainStatus::ERROR_SUBDIRECTORY)), null, 'label');

        self::assertSame('error', $rows['health_endpoint']['state']);
        self::assertStringStartsWith('health_override_active', $rows['health_endpoint']['value']);
        self::assertSame('error', $rows['health_last_failure']['state']);
        self::assertSame('health_costs_absent', $rows['health_costs']['value']);
        self::assertArrayNotHasKey('health_cookie_policy', $rows, 'OpenCart 3 has no cookie policy');
        self::assertSame('health_domain_subdirectory', $rows['health_domain']['value']);
    }

    public function testDeliveryLogAndRetryNow(): void
    {
        $p = (new Pipeline())->enable();
        $p->http->willAnswer(HttpResponse::transportError('timeout'));
        $p->orders->add(OcFixtures::order('3.0.3.8', 'a-cod-order'));
        $p->purchases->onHistory(1, 1);
        $log = new DeliveryLog($p->queue, $p->trigger, new EchoTranslator(), $p->clock);

        $entries = $log->entries();
        self::assertCount(1, $entries);
        self::assertSame('log_type_purchase', $entries[0]['type']);
        self::assertSame('log_status_queued', $entries[0]['status']);

        $report = $log->retryNow();
        self::assertNotNull($report);
        self::assertSame(1, $report->delivered());
        self::assertSame('retry_summary{processed=1,delivered=1,failed=0,dead=0,parked=0}', $log->summary($report));
        self::assertSame('retry_nothing', $log->summary($log->retryNow()));
        self::assertSame('retry_locked', $log->summary(null));
    }

    public function testOtherTags(): void
    {
        $detector = new OtherTagsDetector();

        self::assertSame(['google'], $detector->otherExtensions(['axitrace', 'google', 'Google', '']));
        self::assertSame(['gtag', 'meta'], $detector->scan('<script>gtag("config");fbq("init")</script>'));
        self::assertSame([], $detector->scan('<html></html>'));
    }

    public function testUninstallRemovesTablesSettingsOfEveryStoreAndTheKeyFile(): void
    {
        $p = (new Pipeline())->enable(0)->enable(3);
        $schema = new SchemaInstaller($p->db, $p->state, new FixedRandom(), static function (): array {
            return [];
        });
        $schema->install();

        $errors = (new Uninstaller($schema, $p->settings, $p->vault))->uninstall();

        self::assertSame([], $errors);
        self::assertSame([], $p->settings->settings);
        foreach (SchemaInstaller::TABLES as $table) {
            self::assertFalse($p->db->tableExists('oc_' . $table));
        }
        self::assertFalse($p->vault->hasUsableKeyFile());
    }

    private function panel(Pipeline $p): HealthPanel
    {
        return new HealthPanel(new DeliveryHealth($p->state, $p->clock), $p->failures, $p->queue, new PlatformInfo('0.1.0', '4.1.0.4', '8.3.0'), new EchoTranslator());
    }
}
