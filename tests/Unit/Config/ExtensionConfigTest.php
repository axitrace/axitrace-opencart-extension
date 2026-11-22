<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Unit\Config;

use Axitrace\OpenCart\Core\Config\ExtensionConfig;
use Axitrace\OpenCart\Core\Consent\ConsentMode;
use Axitrace\OpenCart\Core\Normalizer\ConversionValueBasis;
use Axitrace\OpenCart\Tests\Support\InMemoryConfigStore;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Axitrace\OpenCart\Core\Config\ExtensionConfig
 */
final class ExtensionConfigTest extends TestCase
{
    private const PK = 'pk_live_0123456789abcdef0123456789abcdef';

    public function testEveryKeyCarriesTheAnalyticsPrefix(): void
    {
        foreach (ExtensionConfig::ALL_KEYS as $key) {
            self::assertStringStartsWith(ExtensionConfig::CODE . '_', $key);
        }
        self::assertSame('analytics_axitrace_status', ExtensionConfig::STATUS);
        self::assertSame(ExtensionConfig::ALL_KEYS, array_keys(ExtensionConfig::defaults(false)));
    }

    public function testDefaultsDifferOnlyInTheConsentCookie(): void
    {
        $oc3 = ExtensionConfig::defaults(false);
        $oc4 = ExtensionConfig::defaults(true);

        self::assertSame('', $oc3[ExtensionConfig::CONSENT_COOKIE]);
        self::assertSame('policy', $oc4[ExtensionConfig::CONSENT_COOKIE]);
        unset($oc3[ExtensionConfig::CONSENT_COOKIE], $oc4[ExtensionConfig::CONSENT_COOKIE]);
        self::assertSame($oc3, $oc4);
        self::assertSame('0', $oc3[ExtensionConfig::STATUS]);
        self::assertSame('11,12,13', $oc3[ExtensionConfig::REFUND_STATUSES]);
        self::assertSame('7,8,10,14,16', $oc3[ExtensionConfig::CANCEL_STATUSES]);
        self::assertSame('cod', $oc3[ExtensionConfig::COD_CODES]);
        self::assertSame('1', $oc3[ExtensionConfig::RETURN_ACTION_IDS]);
    }

    public function testANeverSavedStoreReadsTheDefaults(): void
    {
        $config = new ExtensionConfig(new InMemoryConfigStore(), true);

        self::assertFalse($config->isEnabled(3));
        self::assertSame('stat.axitrace.com', $config->trackingDomain(3));
        self::assertSame(ConversionValueBasis::GROSS_TOTAL, $config->valueBasis(3));
        self::assertSame(ConsentMode::OFF, $config->consentMode(3));
        self::assertSame('policy', $config->consentCookie(3));
        self::assertSame([], $config->purchaseStatusIds(3));
        self::assertSame(['cod'], $config->codCodes(3));
        self::assertSame([11, 12, 13], $config->refundStatusIds(3));
        self::assertSame([7, 8, 10, 14, 16], $config->cancelStatusIds(3));
        self::assertTrue($config->returnsRefundEnabled(3));
        self::assertSame([1], $config->returnActionIds(3));
        self::assertSame([], $config->excludedCustomerGroupIds(3));
        self::assertFalse($config->isDebug(3));
    }

    public function testASavedEmptyListStaysEmpty(): void
    {
        $config = new ExtensionConfig(new InMemoryConfigStore([0 => [
            ExtensionConfig::COD_CODES => '',
            ExtensionConfig::REFUND_STATUSES => '',
            ExtensionConfig::RETURNS_REFUND => '0',
            ExtensionConfig::CONSENT_COOKIE => '',
        ]]), true);

        self::assertSame([], $config->codCodes(0));
        self::assertSame([], $config->refundStatusIds(0));
        self::assertFalse($config->returnsRefundEnabled(0));
        self::assertSame('', $config->consentCookie(0));
    }

    public function testTrackingNeedsTheSwitchAndAValidPublicKey(): void
    {
        $store = new InMemoryConfigStore([
            1 => [ExtensionConfig::STATUS => '1', ExtensionConfig::PUBLIC_KEY => self::PK],
            2 => [ExtensionConfig::STATUS => '1', ExtensionConfig::PUBLIC_KEY => 'pk_live_short'],
            3 => [ExtensionConfig::STATUS => '0', ExtensionConfig::PUBLIC_KEY => self::PK],
        ]);
        $config = new ExtensionConfig($store, false);

        self::assertTrue($config->isEnabled(1));
        self::assertSame(self::PK, $config->publicKey(1));
        self::assertFalse($config->isEnabled(2));
        self::assertSame('', $config->publicKey(2));
        self::assertFalse($config->isEnabled(3));
    }

    public function testSettingsAreReadPerStore(): void
    {
        $store = new InMemoryConfigStore([
            0 => [ExtensionConfig::TRACKING_DOMAIN => 'track.shop-one.com', ExtensionConfig::CONSENT_MODE => 'all'],
            1 => [ExtensionConfig::TRACKING_DOMAIN => '  Track.Shop-Two.com ', ExtensionConfig::CONSENT_MODE => 'browser'],
        ]);
        $config = new ExtensionConfig($store, false);

        self::assertSame('track.shop-one.com', $config->trackingDomain(0));
        self::assertSame('track.shop-two.com', $config->trackingDomain(1));
        self::assertSame(ConsentMode::ALL, $config->consentMode(0));
        self::assertSame(ConsentMode::BROWSER, $config->consentMode(1));
    }

    public function testCorruptValuesOnlyDisableFeatures(): void
    {
        $config = new ExtensionConfig(new InMemoryConfigStore([0 => [
            ExtensionConfig::VALUE_BASIS => 'everything',
            ExtensionConfig::CONSENT_MODE => 'sometimes',
            ExtensionConfig::CONSENT_COOKIE => 'bad cookie"name',
            ExtensionConfig::EXCLUDED_CUSTOMER_GROUPS => 'all,2,x,-1,0,2',
            ExtensionConfig::COD_CODES => 'cod, Bank Transfer ,free_checkout',
        ]]), false);

        self::assertSame(ConversionValueBasis::GROSS_TOTAL, $config->valueBasis(0));
        self::assertSame(ConsentMode::OFF, $config->consentMode(0));
        self::assertSame('', $config->consentCookie(0));
        self::assertSame([2], $config->excludedCustomerGroupIds(0));
        self::assertSame(['cod', 'free_checkout'], $config->codCodes(0));
    }

    public function testTheRefundedReturnActionIsLookedUpOnlyWhenNeededAndOnce(): void
    {
        $calls = 0;
        $source = static function () use (&$calls): array {
            ++$calls;

            return [4];
        };
        $config = new ExtensionConfig(new InMemoryConfigStore([0 => [ExtensionConfig::RETURN_ACTION_IDS => '2']]), true, $source);

        self::assertTrue($config->isEnabled(0) === false && $config->publicKey(0) === '');
        self::assertSame([2], $config->returnActionIds(0));
        self::assertSame(0, $calls, 'a saved value needs no lookup');
        self::assertSame([4], $config->returnActionIds(7));
        self::assertSame([4], $config->returnActionIds(8));
        self::assertSame(1, $calls);
    }

    public function testListsRoundTrip(): void
    {
        self::assertSame('5,1,2', ExtensionConfig::joinList([5, 1, 2]));
        self::assertSame([5, 1, 2], ExtensionConfig::parseIdList(' 5, 1,2,5 '));
        self::assertSame([], ExtensionConfig::parseIdList(''));
    }
}
