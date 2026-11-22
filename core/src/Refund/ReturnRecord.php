<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Refund;

/** One OpenCart `return` row, as the returns event reads it after an edit. */
final class ReturnRecord
{
    private int $returnId;
    private int $orderId;
    private int $productId;
    private int $quantity;
    private int $returnActionId;

    public function __construct(int $returnId, int $orderId, int $productId, int $quantity, int $returnActionId)
    {
        $this->returnId = $returnId;
        $this->orderId = $orderId;
        $this->productId = $productId;
        $this->quantity = $quantity;
        $this->returnActionId = $returnActionId;
    }

    public function returnId(): int { return $this->returnId; }
    public function orderId(): int { return $this->orderId; }
    public function productId(): int { return $this->productId; }
    public function quantity(): int { return $this->quantity; }
    public function returnActionId(): int { return $this->returnActionId; }
}
