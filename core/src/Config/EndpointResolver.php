<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Config;

use Axitrace\OpenCart\Core\Adapter\EnvironmentInterface;

/**
 * Turns the tracking domain setting into the base URLs the extension talks to:
 * - ingestion API and SDK: `https://<tracking domain>` (a refused domain falls back to
 *   stat.axitrace.com and reports the error for the settings page);
 * - store domain claim: `https://axitrace.com`.
 *
 * Developer override (A13, A29): only when the shop's config.php defines AXITRACE_DEV_MODE as true
 * AND the matching environment variable holds an http(s) URL, that URL replaces the base verbatim
 * (http and private addresses allowed, which a local E2E stack needs). It is never stored and never
 * offered in the form, so a production shop cannot render or save it; the admin shows a red banner
 * while it is active.
 */
final class EndpointResolver
{
    public const DEFAULT_BASE_URL = 'https://' . ExtensionConfig::DEFAULT_TRACKING_DOMAIN;
    public const DEFAULT_CLAIM_BASE_URL = 'https://axitrace.com';

    public const ENV_API_OVERRIDE = 'AXITRACE_DEV_API_BASE_URL';
    public const ENV_SDK_OVERRIDE = 'AXITRACE_DEV_SDK_BASE_URL';
    public const ENV_CLAIM_OVERRIDE = 'AXITRACE_DEV_ADMIN_BASE_URL';

    private EnvironmentInterface $environment;

    private TrackingDomainPolicy $policy;

    public function __construct(EnvironmentInterface $environment, TrackingDomainPolicy $policy)
    {
        $this->environment = $environment;
        $this->policy = $policy;
    }

    /**
     * @param bool $verifyDns false for browser-side URLs rendered on every page (no DNS lookup per
     *                        page view); true before any server-to-server call
     */
    public function resolve(string $trackingDomain, bool $verifyDns = true): ResolvedEndpoints
    {
        $domain = TrackingDomainPolicy::normalize($trackingDomain);
        if ($domain === '') {
            $domain = ExtensionConfig::DEFAULT_TRACKING_DOMAIN;
        }

        $error = $this->policy->check($domain, $verifyDns);
        $base = $error === null ? 'https://' . $domain : self::DEFAULT_BASE_URL;
        $rejected = $error === null ? '' : $domain;

        if (!$this->environment->isDevMode()) {
            return new ResolvedEndpoints($base, $base, self::DEFAULT_CLAIM_BASE_URL, $error, $rejected);
        }

        $api = $this->override(self::ENV_API_OVERRIDE);
        $sdk = $this->override(self::ENV_SDK_OVERRIDE);
        $claim = $this->override(self::ENV_CLAIM_OVERRIDE);

        return new ResolvedEndpoints(
            $api ?? $base,
            $sdk ?? $base,
            $claim ?? self::DEFAULT_CLAIM_BASE_URL,
            $error,
            $rejected,
            $api !== null || $sdk !== null || $claim !== null
        );
    }

    private function override(string $name): ?string
    {
        $value = $this->environment->env($name);
        if ($value === null || preg_match('#^https?://[^\s/]+#i', $value) !== 1) {
            return null;
        }

        return rtrim($value, '/');
    }
}
