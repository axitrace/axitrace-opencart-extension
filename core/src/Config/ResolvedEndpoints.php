<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Config;

/**
 * Where the extension sends data: the ingestion API (server to server), the SDK (browser) and
 * the store domain claim (axitrace.com). Base URLs carry no trailing slash.
 */
final class ResolvedEndpoints
{
    private string $apiBaseUrl;

    private string $sdkBaseUrl;

    private string $claimBaseUrl;

    private ?string $error;

    private string $rejectedDomain;

    private bool $overrideActive;

    public function __construct(
        string $apiBaseUrl,
        string $sdkBaseUrl,
        string $claimBaseUrl,
        ?string $error = null,
        string $rejectedDomain = '',
        bool $overrideActive = false
    ) {
        $this->apiBaseUrl = $apiBaseUrl;
        $this->sdkBaseUrl = $sdkBaseUrl;
        $this->claimBaseUrl = $claimBaseUrl;
        $this->error = $error;
        $this->rejectedDomain = $rejectedDomain;
        $this->overrideActive = $overrideActive;
    }

    public function apiBaseUrl(): string
    {
        return $this->apiBaseUrl;
    }

    public function sdkBaseUrl(): string
    {
        return $this->sdkBaseUrl;
    }

    public function claimBaseUrl(): string
    {
        return $this->claimBaseUrl;
    }

    /** A {@see TrackingDomainPolicy} error code when the configured domain was refused. */
    public function error(): ?string
    {
        return $this->error;
    }

    /** The refused domain (the endpoints then use stat.axitrace.com), or ''. */
    public function rejectedDomain(): string
    {
        return $this->rejectedDomain;
    }

    /** True when a developer override replaced at least one base URL: the admin shows a red banner. */
    public function overrideActive(): bool
    {
        return $this->overrideActive;
    }
}
