<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Support;

use Axitrace\OpenCart\Core\Adapter\SessionOutboxInterface;

final class ArraySession implements SessionOutboxInterface
{
    /** @var list<array<string, mixed>> */
    public array $items = [];

    public function load(): array
    {
        return $this->items;
    }

    public function save(array $items): void
    {
        $this->items = $items;
    }
}
