<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Adapter;

final class NativeSecureRandom implements SecureRandomInterface
{
    public function bytes(int $length): string
    {
        if ($length < 1) {
            throw new \InvalidArgumentException('The random length must be positive.');
        }

        return random_bytes($length);
    }
}
