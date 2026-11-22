<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Storefront;

use Axitrace\OpenCart\Core\Config\EndpointResolver;
use Axitrace\OpenCart\Core\Config\ExtensionConfig;
use Axitrace\OpenCart\Core\Version;

/**
 * The storefront block rendered on every page, exactly once (A2): by the analytics extension
 * (L1, OpenCart's header loop) or, when the theme has no loop or OpenCart 4's cookie gate skipped
 * it, by the header view event (L2, {@see inject()} before `</head>` when the marker is absent).
 *
 * The block is `<script type="application/json" id="axitrace-opencart-config">` (never
 * `axitrace-config`, which the SDK's Shopware adapter claims) plus the storefront script tag with
 * `data-axitrace-opencart="1"`. It holds store settings and non-personal page context only: whether
 * the visitor is tracked, the consent decision and the outbox events come from the uncached
 * status endpoint, because page caches share the HTML between visitors.
 */
final class HeaderRenderer
{
    public const ELEMENT_ID = 'axitrace-opencart-config';
    public const SCRIPT_MARKER = 'data-axitrace-opencart="1"';
    public const SDK_PATH = '/axitrack.js';

    private ExtensionConfig $config;

    private EndpointResolver $endpoints;

    public function __construct(ExtensionConfig $config, EndpointResolver $endpoints)
    {
        $this->config = $config;
        $this->endpoints = $endpoints;
    }

    /**
     * @param array<string, mixed> $context          {@see PageContextBuilder::build()}
     * @param bool                 $nativeCookieGate OpenCart 4 with `config_cookie_id` set (A7)
     *
     * @return array<string, mixed>|null null when tracking is off for the store: nothing is rendered
     */
    public function config(int $storeId, array $context, string $statusUrl, bool $nativeCookieGate): ?array
    {
        if (!$this->config->isEnabled($storeId)) {
            return null;
        }

        $sdkBase = $this->endpoints->resolve($this->config->trackingDomain($storeId), false)->sdkBaseUrl();

        return [
            'publicKey' => $this->config->publicKey($storeId),
            'sdkUrl' => $sdkBase . self::SDK_PATH,
            'apiUrl' => $sdkBase,
            'consentMode' => $this->config->consentMode($storeId),
            'consentCookie' => $this->config->consentCookie($storeId),
            'nativeCookieGate' => $nativeCookieGate,
            'statusUrl' => $statusUrl,
            'pageType' => isset($context['pageType']) && is_string($context['pageType']) ? $context['pageType'] : 'page',
            'context' => $context,
            'extensionVersion' => Version::EXTENSION,
            'debug' => $this->config->isDebug($storeId),
        ];
    }

    /**
     * The block, or '' when tracking is off.
     *
     * @param array<string, mixed> $context
     */
    public function render(int $storeId, array $context, string $statusUrl, string $scriptUrl, bool $nativeCookieGate): string
    {
        $config = $this->config($storeId, $context, $statusUrl, $nativeCookieGate);
        if ($config === null) {
            return '';
        }

        return sprintf('<script type="application/json" id="%s">%s</script>', self::ELEMENT_ID, StorefrontJson::encode($config))
            . sprintf('<script src="%s" async %s></script>', htmlspecialchars($scriptUrl, ENT_QUOTES, 'UTF-8'), self::SCRIPT_MARKER);
    }

    public static function contains(string $html): bool
    {
        return strpos($html, 'id="' . self::ELEMENT_ID . '"') !== false;
    }

    /** L2: the block before `</head>` when the page has none yet; the page unchanged otherwise. */
    public static function inject(string $html, string $block): string
    {
        if ($block === '' || self::contains($html)) {
            return $html;
        }
        $position = stripos($html, '</head>');
        if ($position === false) {
            return $html;
        }

        return substr($html, 0, $position) . $block . substr($html, $position);
    }
}
