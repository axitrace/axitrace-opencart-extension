<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Config;

use Axitrace\OpenCart\Core\Adapter\ConfigStoreInterface;
use Axitrace\OpenCart\Core\Consent\ConsentMode;
use Axitrace\OpenCart\Core\Normalizer\ConversionValueBasis;

/**
 * Typed, validated read access to the extension settings of one store. Every stored value is
 * re-validated on read, so a corrupted row can only disable a feature, never put a wrong value on
 * the wire. A key never saved for the store reads as its default; a key saved empty stays empty
 * (a merchant can empty a list), except where noted.
 *
 * Lists are stored as comma-separated strings ({@see joinList()}).
 */
final class ExtensionConfig
{
    /** The OpenCart setting code: OpenCart's header loads analytics extensions by `analytics_<code>_status`. */
    public const CODE = 'analytics_axitrace';

    public const STATUS = 'analytics_axitrace_status';
    public const PUBLIC_KEY = 'analytics_axitrace_public_key';
    /** Ciphertext of {@see SecretKeyVault}; never the plain key. */
    public const SECRET_KEY = 'analytics_axitrace_secret_key';
    public const TRACKING_DOMAIN = 'analytics_axitrace_tracking_domain';
    public const VALUE_BASIS = 'analytics_axitrace_value_basis';
    public const CONSENT_MODE = 'analytics_axitrace_consent_mode';
    public const CONSENT_COOKIE = 'analytics_axitrace_consent_cookie';
    /** Order status ids that send the purchase; empty = OpenCart's processing + complete statuses, read live. */
    public const PURCHASE_STATUSES = 'analytics_axitrace_purchase_statuses';
    public const COD_CODES = 'analytics_axitrace_cod_codes';
    public const REFUND_STATUSES = 'analytics_axitrace_refund_statuses';
    public const CANCEL_STATUSES = 'analytics_axitrace_cancel_statuses';
    public const RETURNS_REFUND = 'analytics_axitrace_returns_refund';
    public const RETURN_ACTION_IDS = 'analytics_axitrace_return_action_ids';
    public const EXCLUDED_CUSTOMER_GROUPS = 'analytics_axitrace_excluded_customer_groups';
    public const DEBUG = 'analytics_axitrace_debug';

    /** Every key the extension stores in OpenCart settings. */
    public const ALL_KEYS = [
        self::STATUS,
        self::PUBLIC_KEY,
        self::SECRET_KEY,
        self::TRACKING_DOMAIN,
        self::VALUE_BASIS,
        self::CONSENT_MODE,
        self::CONSENT_COOKIE,
        self::PURCHASE_STATUSES,
        self::COD_CODES,
        self::REFUND_STATUSES,
        self::CANCEL_STATUSES,
        self::RETURNS_REFUND,
        self::RETURN_ACTION_IDS,
        self::EXCLUDED_CUSTOMER_GROUPS,
        self::DEBUG,
    ];

    public const DEFAULT_TRACKING_DOMAIN = 'stat.axitrace.com';

    /** Payment extension codes sent at placement even outside the purchase statuses. */
    public const DEFAULT_COD_CODES = ['cod'];

    /** Refunded 11, Reversed 12, Chargeback 13 (install/opencart.sql). */
    public const DEFAULT_REFUND_STATUSES = [11, 12, 13];

    /** Canceled 7, Denied 8, Failed 10, Expired 14, Voided 16 (install/opencart.sql). */
    public const DEFAULT_CANCEL_STATUSES = [7, 8, 10, 14, 16];

    /** Return action 1 is "Refunded" on OpenCart 3 and 4.0.2.x; 4.1.x uses 4 (resolved by name at install). */
    public const DEFAULT_RETURN_ACTION_IDS = [1];

    /** OpenCart 4's own cookie consent cookie (`common/cookie`, value 1 or 0). OpenCart 3 has none. */
    public const OPENCART4_CONSENT_COOKIE = 'policy';

    /** The only public key format AxiTrace issues (A47). */
    public const PUBLIC_KEY_PATTERN = '/^pk_live_[a-f0-9]{32}$/';

    /** The only secret key format AxiTrace issues. */
    public const SECRET_KEY_PATTERN = '/^sk_live_[a-f0-9]{64}$/';

    /** DNS host name: labels of letters, digits and hyphens, at least one dot, no port, no path. */
    public const HOST_PATTERN = '/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$/';

    /** Cookie-name-safe subset; the name is echoed into the storefront JSON. */
    public const CONSENT_COOKIE_PATTERN = '/^[A-Za-z0-9_\-.]{1,128}$/';

    /** OpenCart payment extension code. */
    public const COD_CODE_PATTERN = '/^[a-z0-9_]+$/';

    private ConfigStoreInterface $store;

    private bool $openCart4;

    /** @var callable(): list<int> */
    private $returnActionIdsSource;

    /** @var list<int>|null resolved on first need */
    private ?array $defaultReturnActionIds = null;

    /**
     * @param (callable(): list<int>)|null $defaultReturnActionIds the ids of the return action named
     *        "Refunded" in this shop (1 on OpenCart 3 and 4.0.2.x, 4 on 4.1.x), the default of a store
     *        that never saved; called once, and only when that default is needed (a database read)
     */
    public function __construct(ConfigStoreInterface $store, bool $openCart4, ?callable $defaultReturnActionIds = null)
    {
        $this->store = $store;
        $this->openCart4 = $openCart4;
        $this->returnActionIdsSource = $defaultReturnActionIds ?? static function (): array {
            return self::DEFAULT_RETURN_ACTION_IDS;
        };
    }

    /**
     * The values a new store starts with. Tracking stays off until the merchant saves a key.
     *
     * @param list<int> $returnActionIds the "Refunded" return action ids of the shop (resolved by name at install)
     *
     * @return array<string, string>
     */
    public static function defaults(bool $openCart4, array $returnActionIds = self::DEFAULT_RETURN_ACTION_IDS): array
    {
        return [
            self::STATUS => '0',
            self::PUBLIC_KEY => '',
            self::SECRET_KEY => '',
            self::TRACKING_DOMAIN => self::DEFAULT_TRACKING_DOMAIN,
            self::VALUE_BASIS => ConversionValueBasis::GROSS_TOTAL,
            self::CONSENT_MODE => ConsentMode::OFF,
            self::CONSENT_COOKIE => $openCart4 ? self::OPENCART4_CONSENT_COOKIE : '',
            self::PURCHASE_STATUSES => '',
            self::COD_CODES => self::joinList(self::DEFAULT_COD_CODES),
            self::REFUND_STATUSES => self::joinList(self::DEFAULT_REFUND_STATUSES),
            self::CANCEL_STATUSES => self::joinList(self::DEFAULT_CANCEL_STATUSES),
            self::RETURNS_REFUND => '1',
            self::RETURN_ACTION_IDS => self::joinList($returnActionIds),
            self::EXCLUDED_CUSTOMER_GROUPS => '',
            self::DEBUG => '0',
        ];
    }

    public function isOpenCart4(): bool
    {
        return $this->openCart4;
    }

    /** Tracking runs only with the switch on AND a valid public key. */
    public function isEnabled(int $storeId): bool
    {
        return $this->flag(self::STATUS, $storeId) && $this->publicKey($storeId) !== '';
    }

    /** The public key, or '' when unset or malformed. */
    public function publicKey(int $storeId): string
    {
        $key = trim($this->raw(self::PUBLIC_KEY, $storeId));

        return preg_match(self::PUBLIC_KEY_PATTERN, $key) === 1 ? $key : '';
    }

    /** The stored ciphertext of the secret key, or ''; {@see SecretKeyVault::decrypt()} reads it. */
    public function secretKeyCiphertext(int $storeId): string
    {
        return trim($this->raw(self::SECRET_KEY, $storeId));
    }

    /**
     * The tracking domain as stored (lowercase, trimmed); the default when empty. Safety checks
     * belong to {@see TrackingDomainPolicy} through {@see EndpointResolver}.
     */
    public function trackingDomain(int $storeId): string
    {
        $domain = strtolower(trim($this->raw(self::TRACKING_DOMAIN, $storeId)));

        return $domain === '' ? self::DEFAULT_TRACKING_DOMAIN : $domain;
    }

    public function valueBasis(int $storeId): string
    {
        return ConversionValueBasis::fromConfigValue($this->store->get(self::VALUE_BASIS, $storeId));
    }

    public function consentMode(int $storeId): string
    {
        return ConsentMode::fromConfigValue($this->store->get(self::CONSENT_MODE, $storeId));
    }

    /** The consent cookie name, or '' when unset or not a safe cookie name. */
    public function consentCookie(int $storeId): string
    {
        $name = trim($this->valueOrDefault(self::CONSENT_COOKIE, $storeId));

        return preg_match(self::CONSENT_COOKIE_PATTERN, $name) === 1 ? $name : '';
    }

    /**
     * The merchant's purchase statuses; an empty list means "OpenCart's processing and complete
     * statuses, read live" (D8).
     *
     * @return list<int>
     */
    public function purchaseStatusIds(int $storeId): array
    {
        return self::parseIdList($this->raw(self::PURCHASE_STATUSES, $storeId));
    }

    /**
     * @return list<string>
     */
    public function codCodes(int $storeId): array
    {
        return self::parseCodeList($this->valueOrDefault(self::COD_CODES, $storeId));
    }

    /**
     * @return list<int>
     */
    public function refundStatusIds(int $storeId): array
    {
        return self::parseIdList($this->valueOrDefault(self::REFUND_STATUSES, $storeId));
    }

    /**
     * @return list<int>
     */
    public function cancelStatusIds(int $storeId): array
    {
        return self::parseIdList($this->valueOrDefault(self::CANCEL_STATUSES, $storeId));
    }

    public function returnsRefundEnabled(int $storeId): bool
    {
        return (int) $this->valueOrDefault(self::RETURNS_REFUND, $storeId) === 1;
    }

    /**
     * @return list<int>
     */
    public function returnActionIds(int $storeId): array
    {
        return self::parseIdList($this->valueOrDefault(self::RETURN_ACTION_IDS, $storeId));
    }

    /**
     * Ids of the excluded customer groups. Non-numeric entries are dropped, so a corrupted value
     * can only exclude less, never everyone.
     *
     * @return list<int>
     */
    public function excludedCustomerGroupIds(int $storeId): array
    {
        return self::parseIdList($this->raw(self::EXCLUDED_CUSTOMER_GROUPS, $storeId));
    }

    public function isDebug(int $storeId): bool
    {
        return $this->flag(self::DEBUG, $storeId);
    }

    /**
     * @param list<int|string> $values
     */
    public static function joinList(array $values): string
    {
        return implode(',', array_map('strval', $values));
    }

    /**
     * Positive integer ids, deduplicated, in stored order.
     *
     * @return list<int>
     */
    public static function parseIdList(string $raw): array
    {
        $ids = [];
        foreach (explode(',', $raw) as $part) {
            $part = trim($part);
            if ($part !== '' && ctype_digit($part) && (int) $part > 0) {
                $ids[] = (int) $part;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @return list<string>
     */
    public static function parseCodeList(string $raw): array
    {
        $codes = [];
        foreach (explode(',', $raw) as $part) {
            $code = trim($part);
            if ($code !== '' && preg_match(self::COD_CODE_PATTERN, $code) === 1) {
                $codes[] = $code;
            }
        }

        return array_values(array_unique($codes));
    }

    private function flag(string $key, int $storeId): bool
    {
        return (int) $this->raw($key, $storeId) === 1;
    }

    private function raw(string $key, int $storeId): string
    {
        return (string) $this->store->get($key, $storeId);
    }

    /** The stored value, or the default when the key was never saved for the store. */
    private function valueOrDefault(string $key, int $storeId): string
    {
        $value = $this->store->get($key, $storeId);
        if ($value !== null) {
            return $value;
        }
        if ($key === self::RETURN_ACTION_IDS) {
            if ($this->defaultReturnActionIds === null) {
                $this->defaultReturnActionIds = ($this->returnActionIdsSource)();
            }

            return self::joinList($this->defaultReturnActionIds);
        }

        return self::defaults($this->openCart4)[$key] ?? '';
    }
}
