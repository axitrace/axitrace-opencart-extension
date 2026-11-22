<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Adapter;

/**
 * The developer override switch (A13): the constant AXITRACE_DEV_MODE defined true in the shop's
 * config.php, and the process environment variables it unlocks.
 */
interface EnvironmentInterface
{
    public function isDevMode(): bool;

    /** The process environment variable, trimmed, or null when unset or empty. */
    public function env(string $name): ?string;
}
