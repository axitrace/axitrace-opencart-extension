<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Unit\Platform;

use Axitrace\OpenCart\Core\Admin\DeliveryLog;
use Axitrace\OpenCart\Core\Admin\HealthPanel;
use Axitrace\OpenCart\Core\Admin\SettingsValidator;
use Axitrace\OpenCart\Core\Config\ExtensionConfig;
use Axitrace\OpenCart\Core\Cost\CostInput;
use Axitrace\OpenCart\Core\Install\Requirements;
use Axitrace\OpenCart\Platform\ArrayTranslator;
use Axitrace\OpenCart\Platform\EventMap;
use Axitrace\OpenCart\Platform\OcDb;
use Axitrace\OpenCart\Platform\OcSettings;
use Axitrace\OpenCart\Tests\Support\OcFixtures;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Axitrace\OpenCart\Platform\EventMap
 * @covers \Axitrace\OpenCart\Platform\ArrayTranslator
 * @covers \Axitrace\OpenCart\Platform\OcDb
 * @covers \Axitrace\OpenCart\Platform\OcSettings
 */
final class PlatformTest extends TestCase
{
    public function testOpenCart3TriggersAreTheObservedOnes(): void
    {
        $triggers = array_column(EventMap::openCart3(), 'trigger');

        self::assertContains('catalog/model/checkout/order/addOrderHistory/after', $triggers);
        self::assertContains('catalog/controller/checkout/payment_method/save/after', $triggers);
        self::assertContains('admin/model/sale/return/addReturn/after', $triggers);
        self::assertContains('catalog/view/common/header/after', $triggers);
        self::assertSame('extension/axitrace/event/history', EventMap::action(false, 'history'));
        self::assertCount(count(EventMap::openCart3()), array_unique(array_column(EventMap::openCart3(), 'code')));
    }

    public function testOpenCart4RegistersBothModelFormsAndOnlyTheWildcardHeader(): void
    {
        $triggers = array_column(EventMap::openCart4(), 'trigger');

        self::assertContains('catalog/model/checkout/order/addHistory/after', $triggers, '4.0.2.x');
        self::assertContains('catalog/model/checkout/order.addHistory/after', $triggers, '4.1.x');
        self::assertContains('admin/model/sale/returns.addReturn/after', $triggers);
        self::assertContains('catalog/view/*common/header/after', $triggers);
        self::assertNotContains('catalog/view/common/header/after', $triggers);
        self::assertSame('extension/axitrace/event.history', EventMap::action(true, 'history'));
        self::assertCount(count(EventMap::openCart4()), array_unique(array_column(EventMap::openCart4(), 'code')));
        foreach (EventMap::codes(true) as $code) {
            self::assertStringStartsWith('axitrace_', $code);
        }
    }

    public function testTheTriggersMatchTheCapturedFixtures(): void
    {
        $observed = [];
        foreach (OcFixtures::ALL_TAGS as $tag) {
            foreach (['a-cod-order', 'b2-admin-status-processing'] as $step) {
                foreach (OcFixtures::step($tag, $step)['events'] as $event) {
                    $observed[(string) $event['trigger']] = true;
                }
            }
        }

        foreach (['catalog/model/checkout/order/addOrderHistory/after', 'catalog/model/checkout/order.addHistory/after', 'catalog/model/checkout/order/addHistory/after'] as $trigger) {
            self::assertArrayHasKey($trigger, $observed);
        }
    }

    public function testEveryStringTheExtensionUsesExists(): void
    {
        $strings = ArrayTranslator::englishStrings();
        $keys = array_merge(
            SettingsValidator::messageKeys(),
            HealthPanel::MESSAGE_KEYS,
            DeliveryLog::MESSAGE_KEYS,
            [CostInput::ERROR_PRODUCT_COST, CostInput::ERROR_ADJUSTMENT, 'error_key_file', Requirements::ERROR_PHP_VERSION, Requirements::ERROR_CURL, Requirements::ERROR_OPENSSL],
            ['text_cost_card_title', 'entry_cost_price', 'help_cost_price', 'entry_cost_adjustments', 'help_cost_adjustments']
        );
        foreach (['gross_total', 'gross_excl_shipping', 'net_total', 'net_excl_shipping'] as $basis) {
            $keys[] = 'text_value_basis_' . $basis;
        }
        foreach (['off', 'browser', 'all'] as $mode) {
            $keys[] = 'text_consent_' . $mode;
        }
        foreach (['oc3/upload/admin/view/template/extension/analytics/axitrace.twig', 'oc4/admin/view/template/analytics/axitrace.twig'] as $template) {
            preg_match_all('/\bt\.([a-z0-9_]+)/', (string) file_get_contents(__DIR__ . '/../../../' . $template), $m);
            $keys = array_merge($keys, $m[1]);
        }

        foreach (array_unique($keys) as $key) {
            self::assertArrayHasKey($key, $strings, $key);
        }
    }

    public function testTheLabelsTheDocsPageUses(): void
    {
        $strings = ArrayTranslator::englishStrings();
        $labels = ['Status', 'Public key', 'Secret key', 'Tracking domain', 'Conversion value', 'Cookie consent', 'Consent cookie name', 'Purchase statuses', 'Cash on delivery payment codes', 'Refund statuses', 'Cancellation statuses', 'Partial refunds from Returns', 'Customer groups excluded from tracking', 'Debug mode', 'AxiTrace cost price', 'Retry now', 'Cron URL'];
        foreach ($labels as $label) {
            self::assertContains($label, $strings, $label);
        }
        self::assertStringContainsString('Auto-verification needs the store at the root of its domain', $strings['health_domain_subdirectory']);
        self::assertStringStartsWith('Developer endpoint override active', $strings['text_override_active']);
        self::assertSame('No delivery yet', $strings['health_none_yet']);
    }

    public function testSettingsStoreOnTheOpenCartSettingTable(): void
    {
        $settings = new OcSettings(new OcDb(new FakeOpenCartDb(), 'oc_'));

        self::assertNull($settings->get(ExtensionConfig::STATUS, 0));
        $settings->replaceAll([ExtensionConfig::STATUS => '1', ExtensionConfig::PUBLIC_KEY => 'pk', 'config_name' => 'ignored'], 1);
        self::assertSame('1', $settings->get(ExtensionConfig::STATUS, 1));
        self::assertNull($settings->get('config_name', 1), 'only analytics_axitrace_* keys are written');
        self::assertSame(['5', '1'], $settings->core('config_processing_status', 0));
        self::assertSame([0, 3], $settings->storeIds());

        $settings->deleteAll(1);
        self::assertNull($settings->get(ExtensionConfig::STATUS, 1));
    }
}
