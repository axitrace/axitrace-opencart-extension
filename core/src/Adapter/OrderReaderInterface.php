<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Adapter;

use Axitrace\OpenCart\Core\Purchase\OrderData;

/**
 * Reads OpenCart orders into plain values for the purchase and refund pipeline. The adapters hide
 * the differences between versions (OpenCart 3 `payment_code`, OpenCart 4 `payment_method` JSON;
 * `order_option.product_option_value_id` resolved to the global `option_value_id`).
 */
interface OrderReaderInterface
{
    /** The order with its lines and totals, or null when it does not exist. */
    public function order(int $orderId): ?OrderData;
}
