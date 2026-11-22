<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Adapter;

/**
 * Reads OpenCart orders as plain rows for the purchase and refund pipeline. The adapters hide the
 * differences between versions (OpenCart 3 `payment_code`, OpenCart 4 `payment_method` JSON).
 */
interface OrderReaderInterface
{
    /**
     * The `order` row, or null when the order does not exist. Keys are the OpenCart column names;
     * the adapter adds `payment_code`, the payment extension code (OpenCart 4: `payment_method.code`
     * up to the first dot).
     *
     * @return array<string, string|null>|null
     */
    public function order(int $orderId): ?array;

    /**
     * The `order_product` rows of the order, each with an `options` list of its `order_option` rows.
     *
     * @return list<array<string, mixed>>
     */
    public function products(int $orderId): array;

    /**
     * The `order_total` rows of the order (code, title, value, sort_order).
     *
     * @return list<array<string, string|null>>
     */
    public function totals(int $orderId): array;
}
