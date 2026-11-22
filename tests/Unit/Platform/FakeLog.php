<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Unit\Platform;

final class FakeLog
{
    /** @var list<string> */
    public array $lines = [];

    public function write(string $message): void
    {
        $this->lines[] = $message;
    }
}
