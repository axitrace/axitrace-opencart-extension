<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Normalizer;

/** Versions reported with every purchase (A26: payload only, no panel reader). */
final class PlatformInfo
{
    private string $pluginVersion;
    private string $ocVersion;
    private string $phpVersion;

    public function __construct(string $pluginVersion, string $ocVersion, string $phpVersion)
    {
        $this->pluginVersion = $pluginVersion;
        $this->ocVersion = $ocVersion;
        $this->phpVersion = $phpVersion;
    }

    public function pluginVersion(): string { return $this->pluginVersion; }
    /** OpenCart's own VERSION constant. */
    public function ocVersion(): string { return $this->ocVersion; }
    public function phpVersion(): string { return $this->phpVersion; }
}
