<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Consent;

/**
 * The OpenCart 4 core cookie policy as the storefront header decides it (A7). OpenCart's own header
 * loads analytics when `!config_cookie_id || cookie policy is truthy`; common/cookie.confirm sets the
 * `policy` cookie httpOnly to 1 or 0. Because the storefront script can never read an httpOnly cookie,
 * the server decides: the gate is closed only while the policy page is set and the shopper has not
 * agreed. OpenCart 3 has no cookie policy at all.
 */
final class NativeCookieGate
{
    public const COOKIE = 'policy';

    /**
     * @param array<string, string> $cookies request cookies
     */
    public static function closed(bool $openCart4, int $cookieInformationId, array $cookies): bool
    {
        if (!$openCart4 || $cookieInformationId <= 0) {
            return false;
        }
        $policy = $cookies[self::COOKIE] ?? '';

        return $policy === '' || $policy === '0';
    }
}
