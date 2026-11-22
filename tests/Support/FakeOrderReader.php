<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Support;

use Axitrace\OpenCart\Core\Adapter\OrderReaderInterface;
use Axitrace\OpenCart\Core\Purchase\OrderData;

final class FakeOrderReader implements OrderReaderInterface
{
    /** @var array<int, OrderData> */
    public array $orders = [];

    public bool $throw = false;

    public string $throwMessage = 'database gone';

    public function add(OrderData $order): self
    {
        $this->orders[$order->orderId()] = $order;

        return $this;
    }

    public function order(int $orderId): ?OrderData
    {
        if ($this->throw) {
            throw new \RuntimeException($this->throwMessage, 1062);
        }

        return $this->orders[$orderId] ?? null;
    }
}
