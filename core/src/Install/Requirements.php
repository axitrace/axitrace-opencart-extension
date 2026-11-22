<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Install;

/**
 * What the extension needs from the server (A14, A27): PHP 7.4 or newer, curl and openssl.
 *
 * This file deliberately uses PHP 7.0 syntax only (no typed properties, no arrow functions): an
 * adapter's install() calls it before loading any other core class, so a shop on an older PHP
 * gets a clear message instead of a parse error. OpenCart 3.0.3.x itself runs from PHP 7.3.
 */
final class Requirements
{
    const MIN_PHP_VERSION_ID = 70400;
    const MIN_PHP_VERSION = '7.4';

    const ERROR_PHP_VERSION = 'error_php_version';
    const ERROR_CURL = 'error_curl_missing';
    const ERROR_OPENSSL = 'error_openssl_missing';

    /**
     * Language keys of the unmet requirements, with their placeholders; empty when all are met.
     *
     * @param callable(string): bool $functionExists function_exists() in production
     *
     * @return array<string, array<string, string>> language key => placeholders
     */
    public static function unmet(int $phpVersionId, string $phpVersion, callable $functionExists): array
    {
        $unmet = [];
        if ($phpVersionId < self::MIN_PHP_VERSION_ID) {
            $unmet[self::ERROR_PHP_VERSION] = ['required' => self::MIN_PHP_VERSION, 'current' => $phpVersion];
        }
        if (!$functionExists('curl_init')) {
            $unmet[self::ERROR_CURL] = [];
        }
        if (!$functionExists('openssl_encrypt')) {
            $unmet[self::ERROR_OPENSSL] = [];
        }

        return $unmet;
    }

    /**
     * The requirements of the running PHP.
     *
     * @return array<string, array<string, string>>
     */
    public static function unmetHere(): array
    {
        return self::unmet(PHP_VERSION_ID, PHP_VERSION, 'function_exists');
    }
}
