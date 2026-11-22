<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Cost;

use Axitrace\OpenCart\Core\Purchase\OrderLine;

/**
 * The cost per unit of one order line, in the ORDER currency: the product-level cost plus the
 * adjustments of the option values the buyer chose, multiplied by the order's `currency_value`.
 * A line without a product-level cost, or whose cost is zero or negative, has no cost: AxiTrace
 * then applies the workspace's default margin, which is better than a wrong cost of 0. Pure.
 */
final class UnitCostResolver
{
    /**
     * @param array<int, float> $costs option value id (0 = product) => cost, of the line's product
     */
    public function unitCost(OrderLine $line, array $costs, float $currencyValue): ?float
    {
        if (!isset($costs[ProductCostRepository::PRODUCT_LEVEL]) || !is_finite($currencyValue) || $currencyValue <= 0.0) {
            return null;
        }

        $cost = $costs[ProductCostRepository::PRODUCT_LEVEL];
        foreach ($line->optionValueIds() as $optionValueId) {
            $cost += $costs[$optionValueId] ?? 0.0;
        }

        if (!is_finite($cost) || $cost <= 0.0) {
            return null;
        }

        return round($cost * $currencyValue, 4);
    }
}
