<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Storefront;

/**
 * JSON for a `<script type="application/json">` element and the status endpoint (A45): `<`, `>`,
 * `&`, `'` and `"` are escaped as \u00XX, so no value (a product name is hostile HTML) can close the
 * element or break out of it.
 */
final class StorefrontJson
{
    public const FLAGS = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;

    private function __construct()
    {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function encode(array $data): string
    {
        // Shortest round-trip float representation (19.12, not 19.120000000000001).
        $precision = ini_get('serialize_precision');
        ini_set('serialize_precision', '-1');
        try {
            return (string) json_encode($data, self::FLAGS);
        } finally {
            if ($precision !== false) {
                ini_set('serialize_precision', $precision);
            }
        }
    }
}
