<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Snapshot;

use Axitrace\OpenCart\Core\Adapter\LoggerInterface;
use Axitrace\OpenCart\Core\Adapter\RequestContextInterface;
use Axitrace\OpenCart\Core\Consent\ConsentGate;
use Axitrace\OpenCart\Core\Normalizer\ClickIdReader;

/**
 * The attribution snapshot of the buyer's own request (the confirm request that creates the
 * order, `addOrder/after`): AxiTrace visitor and session ids, ad platform browser and click ids,
 * the consent decision, IP address, user agent and the page URL. The purchase is sent later (IPN
 * callback, admin status change) from a request that no longer sees any of this.
 *
 * Every cookie is validated against its known format; a malformed or empty value is left out,
 * never forwarded. Keys whose value is unknown are absent.
 */
final class SnapshotBuilder
{
    private const FBP_PATTERN = '/^fb\.\d+\.\d+\.\d+$/';
    private const FBC_PATTERN = '/^fb\.\d+\.\d+\.[A-Za-z0-9_-]+$/';
    private const GA_PATTERN = '/^GA\d+\.\d+\.\d+\.\d+$/';
    private const GA_SESSION_PATTERN = '/^GS\d+\./';
    private const TTP_PATTERN = '/^[A-Za-z0-9_.-]{8,128}$/';
    private const RDT_UUID_PATTERN = '/^(\d{10,16}\.)?[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i';
    private const OBREF_PATTERN = '/^[\x21-\x7E]{1,500}$/';
    private const AXITRACE_ID_PATTERN = '/^[A-Za-z0-9_-]{8,64}$/';

    private const MAX_UA_LENGTH = 512;
    private const MAX_GA_SESSION_LENGTH = 256;
    private const MAX_URL_LENGTH = 2048;

    /** Snapshot key => [cookie name, format]. */
    private const COOKIES = [
        'visitorId' => ['vt_vid', self::AXITRACE_ID_PATTERN],
        'sessionId' => ['vt_sid', self::AXITRACE_ID_PATTERN],
        'fbp' => ['_fbp', self::FBP_PATTERN],
        'fbc' => ['_fbc', self::FBC_PATTERN],
        'ga' => ['_ga', self::GA_PATTERN],
        'ttp' => ['_ttp', self::TTP_PATTERN],
        'rdtUuid' => ['_rdt_uuid', self::RDT_UUID_PATTERN],
        'obref' => ['__obref', self::OBREF_PATTERN],
    ];

    /** Snapshot keys that identify the buyer; blanked by the 30-day retention pass (A44). */
    public const PERSONAL_KEYS = ['visitorId', 'sessionId', 'fbp', 'fbc', 'ga', 'gaSession', 'ttp', 'rdtUuid', 'obref', 'clickIds', 'clientIp', 'userAgent', 'landingUrl'];

    private ClickIdReader $clickIdReader;

    private ConsentGate $consentGate;

    public function __construct(ClickIdReader $clickIdReader, ConsentGate $consentGate)
    {
        $this->clickIdReader = $clickIdReader;
        $this->consentGate = $consentGate;
    }

    /**
     * @param string $consentCookie the configured consent cookie name ('' = none)
     *
     * @return array<string, mixed>
     */
    public function build(RequestContextInterface $request, string $consentCookie, int $nowMs): array
    {
        $cookies = $request->cookies();
        $snapshot = [];

        foreach (self::COOKIES as $key => $spec) {
            $value = trim($cookies[$spec[0]] ?? '');
            if ($value !== '' && preg_match($spec[1], $value) === 1) {
                $snapshot[$key] = $value;
            }
        }

        $gaSession = self::gaSession($cookies);
        if ($gaSession !== null) {
            $snapshot['gaSession'] = $gaSession;
        }

        $clickIds = $this->clickIdReader->read($cookies, $request->query(), $nowMs);
        if ($clickIds !== []) {
            ksort($clickIds);
            $snapshot['clickIds'] = $clickIds;
        }

        $consent = $this->consentGate->decisionFromCookie($consentCookie, $consentCookie !== '' ? ($cookies[$consentCookie] ?? null) : null);
        if ($consent !== null) {
            $snapshot['consent'] = $consent;
        }

        $ip = self::validIp($request->clientIp());
        if ($ip !== '') {
            $snapshot['clientIp'] = $ip;
        }

        $userAgent = self::userAgent($request->userAgent());
        if ($userAgent !== '') {
            $snapshot['userAgent'] = $userAgent;
        }

        $url = $request->url();
        if ($url !== '' && strlen($url) <= self::MAX_URL_LENGTH && filter_var($url, FILTER_VALIDATE_URL) !== false) {
            $snapshot['landingUrl'] = $url;
        }

        ksort($snapshot);

        return $snapshot;
    }

    /**
     * Adds the option value ids of every order line, in order (`addOrder` arguments
     * `products[].option[].option_value_id`; text, date and file options have none and are skipped).
     *
     * @param array<string, mixed>                                $snapshot
     * @param list<array{productId: int, optionValueIds: list<int>}> $lineOptions
     *
     * @return array<string, mixed>
     */
    public static function withLineOptions(array $snapshot, array $lineOptions): array
    {
        if ($lineOptions !== []) {
            $snapshot['lineOptions'] = $lineOptions;
        }

        return $snapshot;
    }

    /**
     * The line options stored by {@see withLineOptions()}; malformed entries become empty.
     *
     * @param array<string, mixed>|null $snapshot
     *
     * @return list<array{productId: int, optionValueIds: list<int>}>
     */
    public static function lineOptions(?array $snapshot): array
    {
        $raw = $snapshot['lineOptions'] ?? null;
        if (!is_array($raw)) {
            return [];
        }

        $lines = [];
        foreach (array_values($raw) as $entry) {
            $productId = is_array($entry) && isset($entry['productId']) && is_int($entry['productId']) ? $entry['productId'] : 0;
            $ids = [];
            if (is_array($entry) && isset($entry['optionValueIds']) && is_array($entry['optionValueIds'])) {
                foreach ($entry['optionValueIds'] as $id) {
                    if (is_int($id) && $id > 0) {
                        $ids[] = $id;
                    }
                }
            }
            $lines[] = ['productId' => $productId, 'optionValueIds' => $ids];
        }

        return $lines;
    }

    /**
     * The fallback when no snapshot was captured (a checkout that bypassed the core order model):
     * the order row's own `forwarded_ip` / `ip` and `user_agent`, nothing else.
     *
     * @return array<string, mixed>
     */
    public static function fromOrderRow(string $ip, string $forwardedIp, string $userAgent): array
    {
        $snapshot = [];
        $forwarded = self::validIp(trim(explode(',', $forwardedIp)[0]));
        $clientIp = $forwarded !== '' ? $forwarded : self::validIp($ip);
        if ($clientIp !== '') {
            $snapshot['clientIp'] = $clientIp;
        }
        $agent = self::userAgent($userAgent);
        if ($agent !== '') {
            $snapshot['userAgent'] = $agent;
        }

        return $snapshot;
    }

    /**
     * The snapshot with every personal key removed: only the consent decision survives (A44).
     *
     * @param array<string, mixed> $snapshot
     *
     * @return array<string, mixed>
     */
    public static function withoutPersonalData(array $snapshot): array
    {
        foreach (self::PERSONAL_KEYS as $key) {
            unset($snapshot[$key]);
        }

        return $snapshot;
    }

    /**
     * @param array<string, mixed> $snapshot
     */
    public static function encode(array $snapshot): string
    {
        // Escaped like the storefront JSON: the landing URL and the user agent are visitor input.
        return (string) json_encode($snapshot, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }

    /**
     * @param LoggerInterface|null $logger told why a stored snapshot cannot be read
     *
     * @return array<string, mixed>|null null when the value is not a JSON object
     */
    public static function decode(?string $json, ?LoggerInterface $logger = null): ?array
    {
        if ($json === null || trim($json) === '') {
            return null;
        }
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            if ($logger !== null) {
                $logger->error(sprintf('A stored attribution snapshot is not a JSON object (%s); it is ignored.', json_last_error() !== JSON_ERROR_NONE ? json_last_error_msg() : gettype($decoded)));
            }

            return null;
        }

        $snapshot = [];
        foreach ($decoded as $key => $value) {
            if (is_string($key)) {
                $snapshot[$key] = $value;
            }
        }

        return $snapshot;
    }

    private static function validIp(string $ip): string
    {
        $ip = trim($ip);

        return $ip !== '' && filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : '';
    }

    private static function userAgent(string $userAgent): string
    {
        $userAgent = trim($userAgent);

        return function_exists('mb_substr') ? mb_substr($userAgent, 0, self::MAX_UA_LENGTH) : substr($userAgent, 0, self::MAX_UA_LENGTH);
    }

    /**
     * The first GA4 per-property session cookie (_ga_<container>) with a valid value.
     *
     * @param array<string, string> $cookies
     */
    private static function gaSession(array $cookies): ?string
    {
        foreach ($cookies as $name => $value) {
            if (strpos((string) $name, '_ga_') === 0 && preg_match(self::GA_SESSION_PATTERN, $value) === 1) {
                return substr($value, 0, self::MAX_GA_SESSION_LENGTH);
            }
        }

        return null;
    }
}
