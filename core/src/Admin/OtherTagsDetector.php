<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Admin;

/**
 * "Other tags detected" (T13): other enabled OpenCart analytics extensions (server side), and the
 * tags the admin page's same-origin fetch of the storefront home looks for (client side; the
 * needles are scheme-less so they never count as hard-coded hosts). Both would count purchases a
 * second time next to AxiTrace's deduplicated ones.
 */
final class OtherTagsDetector
{
    public const NEEDLES = [
        'gtag' => 'gtag(',
        'gtm' => 'googletagmanager.com/gtm.js',
        'meta' => 'fbq(',
        'tiktok' => 'analytics.tiktok.com',
    ];

    /**
     * @param list<string> $enabledAnalyticsCodes codes of the enabled analytics extensions of the store
     *
     * @return list<string> the other ones
     */
    public function otherExtensions(array $enabledAnalyticsCodes): array
    {
        $others = [];
        foreach ($enabledAnalyticsCodes as $code) {
            $code = strtolower(trim($code));
            if ($code !== '' && $code !== 'axitrace' && !in_array($code, $others, true)) {
                $others[] = $code;
            }
        }

        return $others;
    }

    /**
     * The tag kinds found in a page's HTML (the same rule the admin script applies).
     *
     * @return list<string> keys of {@see NEEDLES}
     */
    public function scan(string $html): array
    {
        $found = [];
        foreach (self::NEEDLES as $kind => $needle) {
            if (stripos($html, $needle) !== false) {
                $found[] = $kind;
            }
        }

        return $found;
    }
}
