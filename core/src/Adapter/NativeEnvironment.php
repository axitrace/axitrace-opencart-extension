<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Adapter;

/**
 * The developer override is on only when the shop's config.php defines AXITRACE_DEV_MODE as the
 * boolean true: a string "1", an integer or an environment variable never switches it on.
 */
final class NativeEnvironment implements EnvironmentInterface
{
    public const DEV_MODE_CONSTANT = 'AXITRACE_DEV_MODE';

    public function isDevMode(): bool
    {
        return defined(self::DEV_MODE_CONSTANT) && constant(self::DEV_MODE_CONSTANT) === true;
    }

    public function env(string $name): ?string
    {
        $value = getenv($name);
        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        return trim($value);
    }
}
