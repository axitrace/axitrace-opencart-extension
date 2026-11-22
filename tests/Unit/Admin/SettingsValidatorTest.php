<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Unit\Admin;

use Axitrace\OpenCart\Core\Admin\SettingsValidator;
use Axitrace\OpenCart\Core\Config\ExtensionConfig;
use Axitrace\OpenCart\Core\Config\TrackingDomainPolicy;
use Axitrace\OpenCart\Tests\Support\FakeHostResolver;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Axitrace\OpenCart\Core\Admin\SettingsValidator
 * @covers \Axitrace\OpenCart\Core\Admin\SettingsValidation
 */
final class SettingsValidatorTest extends TestCase
{
    private const PK = 'pk_live_0123456789abcdef0123456789abcdef';
    private const SK = 'sk_' . 'live_0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

    public function testAValidFormIsNormalised(): void
    {
        $result = self::validator()->validate([
            ExtensionConfig::STATUS => 'on',
            ExtensionConfig::PUBLIC_KEY => '  ' . self::PK . ' ',
            ExtensionConfig::SECRET_KEY => self::SK,
            ExtensionConfig::TRACKING_DOMAIN => 'Track.Example-Shop.com',
            ExtensionConfig::VALUE_BASIS => 'net_total',
            ExtensionConfig::CONSENT_MODE => 'browser',
            ExtensionConfig::CONSENT_COOKIE => 'cookie_consent',
            ExtensionConfig::PURCHASE_STATUSES => ['2', '5', '5', '3'],
            ExtensionConfig::COD_CODES => 'cod, free_checkout',
            ExtensionConfig::REFUND_STATUSES => '11,12',
            ExtensionConfig::CANCEL_STATUSES => ['7'],
            ExtensionConfig::RETURNS_REFUND => '1',
            ExtensionConfig::RETURN_ACTION_IDS => ['1', '3'],
            ExtensionConfig::EXCLUDED_CUSTOMER_GROUPS => ['2'],
        ]);

        self::assertTrue($result->isValid());
        self::assertSame([], $result->warnings());
        self::assertSame(self::SK, $result->secretKey());
        self::assertFalse($result->clearSecretKey());
        $values = $result->values();
        self::assertArrayNotHasKey(ExtensionConfig::SECRET_KEY, $values, 'the caller adds the ciphertext');
        self::assertSame(array_values(array_diff(ExtensionConfig::ALL_KEYS, [ExtensionConfig::SECRET_KEY])), array_values(array_intersect(ExtensionConfig::ALL_KEYS, array_keys($values))));
        self::assertCount(count(ExtensionConfig::ALL_KEYS) - 1, $values);
        self::assertSame('1', $values[ExtensionConfig::STATUS]);
        self::assertSame(self::PK, $values[ExtensionConfig::PUBLIC_KEY]);
        self::assertSame('track.example-shop.com', $values[ExtensionConfig::TRACKING_DOMAIN]);
        self::assertSame('2,5,3', $values[ExtensionConfig::PURCHASE_STATUSES]);
        self::assertSame('cod,free_checkout', $values[ExtensionConfig::COD_CODES]);
        self::assertSame('11,12', $values[ExtensionConfig::REFUND_STATUSES]);
        self::assertSame('7', $values[ExtensionConfig::CANCEL_STATUSES]);
        self::assertSame('1,3', $values[ExtensionConfig::RETURN_ACTION_IDS]);
        self::assertSame('2', $values[ExtensionConfig::EXCLUDED_CUSTOMER_GROUPS]);
        self::assertSame('0', $values[ExtensionConfig::DEBUG]);
    }

    /**
     * @return array<string, array{array<string, mixed>, string, string}>
     */
    public function invalidForms(): array
    {
        return [
            'public key format' => [[ExtensionConfig::PUBLIC_KEY => 'pk_test_0123456789abcdef0123456789abcdef'], ExtensionConfig::PUBLIC_KEY, SettingsValidator::ERROR_PUBLIC_KEY],
            'public key upper case' => [[ExtensionConfig::PUBLIC_KEY => 'pk_live_0123456789ABCDEF0123456789ABCDEF'], ExtensionConfig::PUBLIC_KEY, SettingsValidator::ERROR_PUBLIC_KEY],
            'enabled without a public key' => [[ExtensionConfig::STATUS => '1'], ExtensionConfig::PUBLIC_KEY, SettingsValidator::ERROR_PUBLIC_KEY_REQUIRED],
            'secret key format' => [[ExtensionConfig::SECRET_KEY => 'sk_live_123'], ExtensionConfig::SECRET_KEY, SettingsValidator::ERROR_SECRET_KEY],
            'value basis' => [[ExtensionConfig::VALUE_BASIS => 'profit'], ExtensionConfig::VALUE_BASIS, SettingsValidator::ERROR_VALUE_BASIS],
            'consent mode' => [[ExtensionConfig::CONSENT_MODE => 'maybe'], ExtensionConfig::CONSENT_MODE, SettingsValidator::ERROR_CONSENT_MODE],
            'consent cookie' => [[ExtensionConfig::CONSENT_COOKIE => 'a"b'], ExtensionConfig::CONSENT_COOKIE, SettingsValidator::ERROR_CONSENT_COOKIE],
            'status id not numeric' => [[ExtensionConfig::PURCHASE_STATUSES => ['5', 'x']], ExtensionConfig::PURCHASE_STATUSES, SettingsValidator::ERROR_ID_LIST],
            'status id zero' => [[ExtensionConfig::REFUND_STATUSES => '0'], ExtensionConfig::REFUND_STATUSES, SettingsValidator::ERROR_ID_LIST],
            'status id negative' => [[ExtensionConfig::CANCEL_STATUSES => '-7'], ExtensionConfig::CANCEL_STATUSES, SettingsValidator::ERROR_ID_LIST],
            'nested array' => [[ExtensionConfig::EXCLUDED_CUSTOMER_GROUPS => [['1']]], ExtensionConfig::EXCLUDED_CUSTOMER_GROUPS, SettingsValidator::ERROR_ID_LIST],
            'return action decimal' => [[ExtensionConfig::RETURN_ACTION_IDS => '1.5'], ExtensionConfig::RETURN_ACTION_IDS, SettingsValidator::ERROR_ID_LIST],
            'cod code upper case' => [[ExtensionConfig::COD_CODES => 'COD'], ExtensionConfig::COD_CODES, SettingsValidator::ERROR_COD_CODES],
            'cod code with a dot' => [[ExtensionConfig::COD_CODES => 'cod.cod'], ExtensionConfig::COD_CODES, SettingsValidator::ERROR_COD_CODES],
        ];
    }

    /**
     * @dataProvider invalidForms
     *
     * @param array<string, mixed> $input
     */
    public function testRefusesInvalidInput(array $input, string $field, string $error): void
    {
        $result = self::validator()->validate($input);

        self::assertFalse($result->isValid());
        self::assertSame([$field => $error], $result->errors());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public function refusedDomains(): array
    {
        return [
            'scheme' => ['https://track.example-shop.com', 'error_tracking_domain_invalid_host'],
            'http' => ['http://track.example-shop.com', 'error_tracking_domain_insecure_scheme'],
            'path' => ['track.example-shop.com/x', 'error_tracking_domain_invalid_host'],
            'ip literal' => ['192.168.1.10', 'error_tracking_domain_ip_literal'],
            'private resolution' => ['internal.example-shop.com', 'error_tracking_domain_private_address'],
            'loopback resolution' => ['loop.example-shop.com', 'error_tracking_domain_private_address'],
            'unresolvable' => ['nowhere.example-shop.com', 'error_tracking_domain_unresolvable'],
        ];
    }

    /**
     * @dataProvider refusedDomains
     */
    public function testARefusedDomainFallsBackWithAWarning(string $domain, string $warning): void
    {
        $result = self::validator()->validate([ExtensionConfig::TRACKING_DOMAIN => $domain]);

        self::assertTrue($result->isValid(), 'a refused domain does not block the save');
        self::assertSame([ExtensionConfig::TRACKING_DOMAIN => $warning], $result->warnings());
        self::assertSame('stat.axitrace.com', $result->values()[ExtensionConfig::TRACKING_DOMAIN]);
    }

    public function testAnEmptyFormSavesSafeValues(): void
    {
        $result = self::validator()->validate([]);

        self::assertTrue($result->isValid());
        self::assertNull($result->secretKey());
        $values = $result->values();
        self::assertSame('0', $values[ExtensionConfig::STATUS]);
        self::assertSame('stat.axitrace.com', $values[ExtensionConfig::TRACKING_DOMAIN]);
        self::assertSame('gross_total', $values[ExtensionConfig::VALUE_BASIS]);
        self::assertSame('off', $values[ExtensionConfig::CONSENT_MODE]);
        self::assertSame('', $values[ExtensionConfig::PURCHASE_STATUSES]);
    }

    public function testClearingTheSecretKeyWins(): void
    {
        $result = self::validator()->validate([
            ExtensionConfig::SECRET_KEY => self::SK,
            SettingsValidator::CLEAR_SECRET_KEY_FIELD => '1',
        ]);

        self::assertTrue($result->clearSecretKey());
        self::assertNull($result->secretKey());
    }

    public function testMessageKeysCoverEveryDomainError(): void
    {
        $keys = SettingsValidator::messageKeys();

        foreach (TrackingDomainPolicy::ALL_ERRORS as $code) {
            self::assertContains('error_tracking_domain_' . $code, $keys);
        }
        self::assertSame($keys, array_values(array_unique($keys)));
    }

    private static function validator(): SettingsValidator
    {
        return new SettingsValidator(new TrackingDomainPolicy(new FakeHostResolver([
            'internal.example-shop.com' => ['10.0.0.7'],
            'loop.example-shop.com' => ['127.0.0.1'],
            'nowhere.example-shop.com' => [],
        ])));
    }
}
