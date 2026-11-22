<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Adapter;

interface SecureRandomInterface
{
    /** The given number of cryptographically secure random bytes. */
    public function bytes(int $length): string;
}
