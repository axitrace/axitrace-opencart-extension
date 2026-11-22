<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Platform;

use Axitrace\OpenCart\Core\Install\Requirements;

/**
 * Builds the request's {@see Services} from OpenCart's registry and constants. The controllers of
 * both branches call {@see unmetRequirements()} before anything else on install, then
 * {@see services()}.
 */
final class Bootstrap
{
    /** @var array<string, Services> one graph per registry */
    private static array $services = [];

    /**
     * @return array<string, array<string, string>>
     */
    public static function unmetRequirements(): array
    {
        return Requirements::unmetHere();
    }

    /**
     * @param object $registry OpenCart's registry
     */
    public static function services($registry, bool $openCart4): Services
    {
        $id = spl_object_hash($registry);
        if (!isset(self::$services[$id])) {
            self::$services[$id] = new Services(
                $registry,
                $openCart4,
                defined('DIR_STORAGE') ? (string) constant('DIR_STORAGE') : sys_get_temp_dir() . '/',
                self::catalogUrls(),
                defined('VERSION') ? (string) constant('VERSION') : ''
            );
        }

        return self::$services[$id];
    }

    /**
     * Store 0's catalog URLs: HTTP(S)_CATALOG in the admin, HTTP(S)_SERVER in the catalog.
     *
     * @return list<string>
     */
    private static function catalogUrls(): array
    {
        $urls = [];
        $names = defined('HTTP_CATALOG') ? ['HTTPS_CATALOG', 'HTTP_CATALOG'] : ['HTTPS_SERVER', 'HTTP_SERVER'];
        foreach ($names as $name) {
            if (defined($name)) {
                $url = (string) constant($name);
                if ($url !== '' && !in_array($url, $urls, true)) {
                    $urls[] = $url;
                }
            }
        }

        return $urls;
    }
}
