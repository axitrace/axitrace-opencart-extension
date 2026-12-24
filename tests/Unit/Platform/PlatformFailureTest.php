<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Unit\Platform;

use Axitrace\OpenCart\Platform\Admin;
use Axitrace\OpenCart\Platform\Services;
use Axitrace\OpenCart\Platform\Storefront;
use PHPUnit\Framework\TestCase;

/**
 * What the OpenCart pages show when the extension's own work fails: never a silently missing
 * feature, never a PHP error page on a machine route.
 *
 * @covers \Axitrace\OpenCart\Platform\Admin
 * @covers \Axitrace\OpenCart\Platform\Storefront
 */
final class PlatformFailureTest extends TestCase
{
    private const FORM = '<html><body><form id="form-product"><div class="tab-content"></div></form></body></html>';

    public function testAFailedCostCardShowsAVisibleEscapedAlertAndIsLogged(): void
    {
        $registry = new FakeRegistry(new FailingOpenCartDb(), ['product_id' => '42']);
        $admin = new Admin(new Services($registry, true, sys_get_temp_dir(), ['http://shop.example.com/'], '4.1.0.4'));

        $page = $admin->productForm(self::FORM);

        self::assertStringContainsString('id="axitrace-cost-card-error"', $page);
        self::assertStringContainsString('AxiTrace cost price could not be loaded: Exception: code 145, Error: Table is crashed', $page);
        self::assertStringNotContainsString('SELECT', $page, 'no SQL on the page');
        self::assertLessThan(strpos($page, '</form>'), strpos($page, 'axitrace-cost-card-error'));
        self::assertStringStartsWith('AxiTrace CRITICAL', $registry->log->lines[0] ?? '');
    }

    public function testTheLastResortCostAlertIsEscaped(): void
    {
        $alert = Admin::plainCostAlert('<script>alert(1)</script>');

        self::assertStringNotContainsString('<script>', $alert);
        self::assertStringContainsString('AxiTrace cost price could not be loaded', $alert);
    }

    public function testAShopThatNeverOpensTheAdminIsUpgradedByAStorefrontRequest(): void
    {
        $db = new FakeOpenCartDb();
        $registry = new FakeRegistry($db);
        $services = new Services($registry, false, sys_get_temp_dir(), ['http://shop.example.com/'], '3.0.3.8');
        $db->installVersion1($services->schema()->createStatements());
        $db->createEventTable(false);
        self::assertFalse($db->hasColumn('oc_axitrace_order', 'pending_payload'));

        (new Storefront($services))->header('<html><head></head><body></body></html>');

        self::assertTrue($db->hasColumn('oc_axitrace_order', 'pending_payload'));
        self::assertTrue($db->hasColumn('oc_axitrace_order', 'purchase_failed_at'));
        self::assertFalse($services->schema()->needsUpgrade());
        self::assertNotSame([], $services->db()->select("SELECT `code` FROM `oc_event` WHERE `code` = 'axitrace_search'"), 'the event the new version added');
        self::assertSame([], $registry->log->lines);
    }

    public function testAnInvalidCostIsShownInTheCardNextTime(): void
    {
        $registry = new FakeRegistry(new FakeOpenCartDb(), ['product_id' => '42'], ['axitrace_cost' => ['product' => '-3']]);
        $admin = new Admin(new Services($registry, false, sys_get_temp_dir(), ['http://shop.example.com/'], '3.0.3.8'));

        $admin->productSave(42);

        $session = $registry->get('session');
        self::assertNotNull($session);
        self::assertStringContainsString('was not saved', (string) ($session->data[Admin::SESSION_COST_WARNINGS][42] ?? ''));
    }

    public function testTheCronRouteAnswersAPlain500WhenItFails(): void
    {
        $registry = new FakeRegistry(new FailingOpenCartDb(), ['token' => 'x']);
        $storefront = new Storefront(new Services($registry, false, sys_get_temp_dir(), ['http://shop.example.com/'], '3.0.3.8'));

        $answer = $storefront->cron();

        self::assertSame(500, $answer['status']);
        self::assertSame("Internal error\n", $answer['body']);
        self::assertStringContainsString('the cron route failed', implode("\n", $registry->log->lines));
        self::assertStringNotContainsString('SELECT', implode("\n", $registry->log->lines));
    }

    public function testTheProofRouteAnswersAPlain500WhenItFails(): void
    {
        $registry = new FakeRegistry(new FailingOpenCartDb(), ['nonce' => 'Zx3_nonce-AbCdEfGhIjKlMnOpQrStUvWxYz0123456789']);
        $storefront = new Storefront(new Services($registry, false, sys_get_temp_dir(), ['http://shop.example.com/'], '3.0.3.8'));

        self::assertSame(500, $storefront->proof()['status']);
    }

    public function testAFailedStatusRouteNeverClaimsTheVisitorIsTracked(): void
    {
        $registry = new FakeRegistry(new FailingOpenCartDb());
        $storefront = new Storefront(new Services($registry, false, sys_get_temp_dir(), ['http://shop.example.com/'], '3.0.3.8'));

        self::assertSame('{"events":[]}', $storefront->status());
    }
}
