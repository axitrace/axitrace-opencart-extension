<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Config;

use Axitrace\OpenCart\Core\Adapter\HostResolverInterface;

/**
 * The SSRF guard of the tracking domain setting (A48), shared by the settings form and the
 * endpoint resolver. A domain is a bare host name: no scheme, port, path, credentials or IP
 * literal, and it must not resolve to a private, loopback or reserved address. The default
 * stat.axitrace.com is always accepted without a lookup.
 */
final class TrackingDomainPolicy
{
    public const ERROR_INSECURE_SCHEME = 'insecure_scheme';
    public const ERROR_INVALID_HOST = 'invalid_host';
    public const ERROR_IP_LITERAL = 'ip_literal';
    public const ERROR_UNRESOLVABLE = 'unresolvable';
    public const ERROR_PRIVATE_ADDRESS = 'private_address';

    public const ALL_ERRORS = [
        self::ERROR_INSECURE_SCHEME,
        self::ERROR_INVALID_HOST,
        self::ERROR_IP_LITERAL,
        self::ERROR_UNRESOLVABLE,
        self::ERROR_PRIVATE_ADDRESS,
    ];

    private HostResolverInterface $hostResolver;

    public function __construct(HostResolverInterface $hostResolver)
    {
        $this->hostResolver = $hostResolver;
    }

    public static function normalize(string $domain): string
    {
        return strtolower(trim($domain));
    }

    /**
     * Why the domain is refused, or null when it is acceptable.
     *
     * @param bool $resolve false skips the DNS lookup (pages rendered for the browser, where only
     *                      the shape matters); server-to-server calls always resolve
     */
    public function check(string $domain, bool $resolve = true): ?string
    {
        $domain = self::normalize($domain);
        if ($domain === ExtensionConfig::DEFAULT_TRACKING_DOMAIN) {
            return null;
        }

        if (preg_match('#^([a-z][a-z0-9+.\-]*):#', $domain, $scheme) === 1 && !self::isIpLiteral($domain)) {
            return $scheme[1] === 'http' ? self::ERROR_INSECURE_SCHEME : self::ERROR_INVALID_HOST;
        }

        if (self::isIpLiteral($domain)) {
            return self::ERROR_IP_LITERAL;
        }

        if (preg_match(ExtensionConfig::HOST_PATTERN, $domain) !== 1) {
            return self::ERROR_INVALID_HOST;
        }

        if (!$resolve) {
            return null;
        }

        $ips = $this->hostResolver->resolve($domain);
        if ($ips === []) {
            return self::ERROR_UNRESOLVABLE;
        }

        foreach ($ips as $ip) {
            if (self::isPrivateOrReservedIp($ip)) {
                return self::ERROR_PRIVATE_ADDRESS;
            }
        }

        return null;
    }

    public static function isIpLiteral(string $host): bool
    {
        $host = trim($host, '[]');

        return filter_var($host, FILTER_VALIDATE_IP) !== false;
    }

    /** True for private, loopback, link-local and otherwise reserved addresses. */
    public static function isPrivateOrReservedIp(string $ip): bool
    {
        $lower = strtolower($ip);
        if ($lower === '::1' || strpos($lower, 'fc') === 0 || strpos($lower, 'fd') === 0 || strpos($lower, 'fe80') === 0) {
            return true;
        }

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }
}
