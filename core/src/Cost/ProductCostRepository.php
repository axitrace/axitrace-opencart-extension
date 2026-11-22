<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Cost;

use Axitrace\OpenCart\Core\Adapter\DbGatewayInterface;

/**
 * Table `axitrace_product_cost` (D3, A10): the extension's own "Cost price" of a product, in the
 * shop's default currency. Option value 0 is the product-level cost; any other row is a +/-
 * adjustment for that global `option_value_id` (OpenCart rewrites `product_option_value` rows on
 * every product save, so its ids cannot be the key).
 */
final class ProductCostRepository
{
    public const PRODUCT_LEVEL = 0;

    private DbGatewayInterface $db;

    public function __construct(DbGatewayInterface $db)
    {
        $this->db = $db;
    }

    /**
     * @return array<int, float> option value id (0 = product) => cost
     */
    public function forProduct(int $productId): array
    {
        $costs = $this->forProducts([$productId]);

        return $costs[$productId] ?? [];
    }

    /**
     * @param list<int> $productIds
     *
     * @return array<int, array<int, float>> product id => option value id => cost
     */
    public function forProducts(array $productIds): array
    {
        $ids = [];
        foreach ($productIds as $id) {
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        if ($ids === []) {
            return [];
        }

        $costs = [];
        foreach ($this->db->select(sprintf(
            'SELECT `product_id`, `option_value_id`, `cost` FROM `%saxitrace_product_cost` WHERE `product_id` IN (%s)',
            $this->db->prefix(),
            implode(',', array_map('intval', array_values($ids)))
        )) as $row) {
            $costs[(int) $row['product_id']][(int) $row['option_value_id']] = (float) $row['cost'];
        }

        return $costs;
    }

    /**
     * Replaces every cost row of the product.
     *
     * @param float|null          $productCost null removes the product-level cost
     * @param array<int, float>   $adjustments option value id => signed adjustment (0 is dropped)
     */
    public function save(int $productId, ?float $productCost, array $adjustments): void
    {
        if ($productId <= 0) {
            throw new \InvalidArgumentException('A cost needs a product id.');
        }

        $this->delete($productId);

        $values = [];
        if ($productCost !== null) {
            $values[] = sprintf("(%d, %d, '%s')", $productId, self::PRODUCT_LEVEL, self::decimal($productCost));
        }
        foreach ($adjustments as $optionValueId => $adjustment) {
            if ($optionValueId > 0 && abs($adjustment) >= 0.00005) {
                $values[] = sprintf("(%d, %d, '%s')", $productId, $optionValueId, self::decimal($adjustment));
            }
        }
        if ($values === []) {
            return;
        }

        $this->db->execute(sprintf(
            'INSERT INTO `%saxitrace_product_cost` (`product_id`, `option_value_id`, `cost`) VALUES %s',
            $this->db->prefix(),
            implode(', ', $values)
        ));
    }

    public function delete(int $productId): void
    {
        $this->db->update(sprintf('DELETE FROM `%saxitrace_product_cost` WHERE `product_id` = %d', $this->db->prefix(), $productId));
    }

    private static function decimal(float $value): string
    {
        return number_format($value, 4, '.', '');
    }
}
