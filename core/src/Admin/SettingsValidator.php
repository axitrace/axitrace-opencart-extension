<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Admin;

use Axitrace\OpenCart\Core\Config\ExtensionConfig;
use Axitrace\OpenCart\Core\Config\TrackingDomainPolicy;
use Axitrace\OpenCart\Core\Consent\ConsentMode;
use Axitrace\OpenCart\Core\Normalizer\ConversionValueBasis;

/**
 * Validates and normalises the posted settings form of one store. Field names are the setting
 * keys ({@see ExtensionConfig}); list fields accept a checkbox array or a comma-separated string.
 * Errors and warnings are language keys of the admin language file.
 *
 * - public key `^pk_live_[a-f0-9]{32}$` (A47), required to enable tracking;
 * - secret key `^sk_live_[a-f0-9]{64}$`, empty keeps the stored key, `axitrace_secret_key_clear`
 *   removes it;
 * - tracking domain host only (A48): a refused domain is saved as stat.axitrace.com with a warning;
 * - status, return action and customer group lists: positive integer ids;
 * - COD codes: `^[a-z0-9_]+$`.
 */
final class SettingsValidator
{
    /** Posted with value 1 to remove the stored secret key. */
    public const CLEAR_SECRET_KEY_FIELD = 'axitrace_secret_key_clear';

    public const ERROR_PUBLIC_KEY = 'error_public_key';
    public const ERROR_PUBLIC_KEY_REQUIRED = 'error_public_key_required';
    public const ERROR_SECRET_KEY = 'error_secret_key';
    public const ERROR_VALUE_BASIS = 'error_value_basis';
    public const ERROR_CONSENT_MODE = 'error_consent_mode';
    public const ERROR_CONSENT_COOKIE = 'error_consent_cookie';
    public const ERROR_ID_LIST = 'error_id_list';
    public const ERROR_COD_CODES = 'error_cod_codes';
    /** Followed by a {@see TrackingDomainPolicy} error code, e.g. error_tracking_domain_ip_literal. */
    public const ERROR_TRACKING_DOMAIN_PREFIX = 'error_tracking_domain_';

    private const ID_LIST_KEYS = [
        ExtensionConfig::PURCHASE_STATUSES,
        ExtensionConfig::REFUND_STATUSES,
        ExtensionConfig::CANCEL_STATUSES,
        ExtensionConfig::RETURN_ACTION_IDS,
        ExtensionConfig::EXCLUDED_CUSTOMER_GROUPS,
    ];

    private const FLAG_KEYS = [
        ExtensionConfig::STATUS,
        ExtensionConfig::RETURNS_REFUND,
        ExtensionConfig::DEBUG,
    ];

    private TrackingDomainPolicy $domainPolicy;

    public function __construct(TrackingDomainPolicy $domainPolicy)
    {
        $this->domainPolicy = $domainPolicy;
    }

    /**
     * Every language key the validator can return, for the language file tests.
     *
     * @return list<string>
     */
    public static function messageKeys(): array
    {
        $keys = [
            self::ERROR_PUBLIC_KEY,
            self::ERROR_PUBLIC_KEY_REQUIRED,
            self::ERROR_SECRET_KEY,
            self::ERROR_VALUE_BASIS,
            self::ERROR_CONSENT_MODE,
            self::ERROR_CONSENT_COOKIE,
            self::ERROR_ID_LIST,
            self::ERROR_COD_CODES,
        ];
        foreach (TrackingDomainPolicy::ALL_ERRORS as $code) {
            $keys[] = self::ERROR_TRACKING_DOMAIN_PREFIX . $code;
        }

        return $keys;
    }

    /**
     * @param array<string, mixed> $input the posted form ($this->request->post)
     */
    public function validate(array $input): SettingsValidation
    {
        $values = [];
        $errors = [];
        $warnings = [];

        foreach (self::FLAG_KEYS as $key) {
            $values[$key] = self::flag($input[$key] ?? null) ? '1' : '0';
        }

        $publicKey = self::text($input[ExtensionConfig::PUBLIC_KEY] ?? null);
        $values[ExtensionConfig::PUBLIC_KEY] = $publicKey;
        if ($publicKey !== '' && preg_match(ExtensionConfig::PUBLIC_KEY_PATTERN, $publicKey) !== 1) {
            $errors[ExtensionConfig::PUBLIC_KEY] = self::ERROR_PUBLIC_KEY;
        } elseif ($publicKey === '' && $values[ExtensionConfig::STATUS] === '1') {
            $errors[ExtensionConfig::PUBLIC_KEY] = self::ERROR_PUBLIC_KEY_REQUIRED;
        }

        $secretKey = self::text($input[ExtensionConfig::SECRET_KEY] ?? null);
        $clearSecretKey = self::flag($input[self::CLEAR_SECRET_KEY_FIELD] ?? null);
        if ($secretKey !== '' && preg_match(ExtensionConfig::SECRET_KEY_PATTERN, $secretKey) !== 1) {
            $errors[ExtensionConfig::SECRET_KEY] = self::ERROR_SECRET_KEY;
            $secretKey = '';
        }

        $domain = TrackingDomainPolicy::normalize(self::text($input[ExtensionConfig::TRACKING_DOMAIN] ?? null));
        if ($domain === '') {
            $domain = ExtensionConfig::DEFAULT_TRACKING_DOMAIN;
        }
        $domainError = $this->domainPolicy->check($domain);
        if ($domainError !== null) {
            $warnings[ExtensionConfig::TRACKING_DOMAIN] = self::ERROR_TRACKING_DOMAIN_PREFIX . $domainError;
            $domain = ExtensionConfig::DEFAULT_TRACKING_DOMAIN;
        }
        $values[ExtensionConfig::TRACKING_DOMAIN] = $domain;

        $basis = strtolower(self::text($input[ExtensionConfig::VALUE_BASIS] ?? null));
        if ($basis === '') {
            $basis = ConversionValueBasis::GROSS_TOTAL;
        }
        if (!ConversionValueBasis::isValid($basis)) {
            $errors[ExtensionConfig::VALUE_BASIS] = self::ERROR_VALUE_BASIS;
        }
        $values[ExtensionConfig::VALUE_BASIS] = $basis;

        $mode = strtolower(self::text($input[ExtensionConfig::CONSENT_MODE] ?? null));
        if ($mode === '') {
            $mode = ConsentMode::OFF;
        }
        if (!ConsentMode::isValid($mode)) {
            $errors[ExtensionConfig::CONSENT_MODE] = self::ERROR_CONSENT_MODE;
        }
        $values[ExtensionConfig::CONSENT_MODE] = $mode;

        $cookie = self::text($input[ExtensionConfig::CONSENT_COOKIE] ?? null);
        if ($cookie !== '' && preg_match(ExtensionConfig::CONSENT_COOKIE_PATTERN, $cookie) !== 1) {
            $errors[ExtensionConfig::CONSENT_COOKIE] = self::ERROR_CONSENT_COOKIE;
        }
        $values[ExtensionConfig::CONSENT_COOKIE] = $cookie;

        foreach (self::ID_LIST_KEYS as $key) {
            $ids = self::idList($input[$key] ?? null);
            if ($ids === null) {
                $errors[$key] = self::ERROR_ID_LIST;
                $ids = [];
            }
            $values[$key] = ExtensionConfig::joinList($ids);
        }

        $codes = self::codeList($input[ExtensionConfig::COD_CODES] ?? null);
        if ($codes === null) {
            $errors[ExtensionConfig::COD_CODES] = self::ERROR_COD_CODES;
            $codes = [];
        }
        $values[ExtensionConfig::COD_CODES] = ExtensionConfig::joinList($codes);

        return new SettingsValidation(
            $values,
            $errors,
            $warnings,
            $secretKey !== '' && !$clearSecretKey ? $secretKey : null,
            $clearSecretKey
        );
    }

    /**
     * @param mixed $value
     */
    private static function text($value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }

    /**
     * @param mixed $value
     */
    private static function flag($value): bool
    {
        return in_array(strtolower(self::text($value)), ['1', 'on', 'true', 'yes'], true);
    }

    /**
     * @param mixed $value
     *
     * @return list<string>|null null when the value is neither a list nor a string
     */
    private static function items($value): ?array
    {
        if ($value === null || $value === '') {
            return [];
        }
        if (is_array($value)) {
            $items = [];
            foreach ($value as $item) {
                if (!is_scalar($item)) {
                    return null;
                }
                $items[] = trim((string) $item);
            }
        } elseif (is_scalar($value)) {
            $items = array_map('trim', preg_split('/[\s,]+/', (string) $value) ?: []);
        } else {
            return null;
        }

        return array_values(array_filter($items, static function (string $item): bool {
            return $item !== '';
        }));
    }

    /**
     * @param mixed $value
     *
     * @return list<int>|null null when any entry is not a positive integer
     */
    private static function idList($value): ?array
    {
        $items = self::items($value);
        if ($items === null) {
            return null;
        }

        $ids = [];
        foreach ($items as $item) {
            if (!ctype_digit($item) || (int) $item < 1) {
                return null;
            }
            $ids[] = (int) $item;
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param mixed $value
     *
     * @return list<string>|null null when any entry is not a payment extension code
     */
    private static function codeList($value): ?array
    {
        $items = self::items($value);
        if ($items === null) {
            return null;
        }

        $codes = [];
        foreach ($items as $item) {
            if (preg_match(ExtensionConfig::COD_CODE_PATTERN, $item) !== 1) {
                return null;
            }
            $codes[] = $item;
        }

        return array_values(array_unique($codes));
    }
}
