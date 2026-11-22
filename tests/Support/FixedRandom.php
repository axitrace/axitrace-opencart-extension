<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Support;

use Axitrace\OpenCart\Core\Adapter\SecureRandomInterface;

/** Deterministic bytes: a counter, so consecutive calls differ. */
final class FixedRandom implements SecureRandomInterface
{
    private int $counter = 0;

    public function bytes(int $length): string
    {
        $bytes = '';
        while (strlen($bytes) < $length) {
            $bytes .= chr($this->counter++ % 256);
        }

        return $bytes;
    }
}
