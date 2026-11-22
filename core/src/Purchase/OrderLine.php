<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Purchase;

/**
 * One `order_product` row. Amounts are in the shop's DEFAULT currency, as OpenCart stores them
 * (`price` is the net unit price, `tax` the unit tax); the normalizer multiplies them by the order's
 * `currency_value`.
 */
final class OrderLine
{
    private int $orderProductId;
    private int $productId;
    private string $model;
    private string $name;
    private int $quantity;
    private float $unitPrice;
    private float $unitTax;
    /** @var list<int> */
    private array $optionValueIds;
    private string $brand;
    private string $category;

    /**
     * @param list<int> $optionValueIds global `option_value_id`s of the chosen options (the adapter
     *                                  resolves them from `order_option.product_option_value_id`)
     */
    public function __construct(
        int $orderProductId,
        int $productId,
        string $model,
        string $name,
        int $quantity,
        float $unitPrice,
        float $unitTax,
        array $optionValueIds = [],
        string $brand = '',
        string $category = ''
    ) {
        $ids = [];
        foreach ($optionValueIds as $id) {
            if ($id > 0) {
                $ids[] = $id;
            }
        }
        $ids = array_values(array_unique($ids));
        sort($ids);

        $this->orderProductId = $orderProductId;
        $this->productId = $productId;
        $this->model = trim($model);
        $this->name = trim($name);
        $this->quantity = $quantity;
        $this->unitPrice = $unitPrice;
        $this->unitTax = $unitTax;
        $this->optionValueIds = $ids;
        $this->brand = trim($brand);
        $this->category = trim($category);
    }

    public function orderProductId(): int { return $this->orderProductId; }
    public function productId(): int { return $this->productId; }
    public function model(): string { return $this->model; }
    public function name(): string { return $this->name; }
    public function quantity(): int { return $this->quantity; }
    /** Net unit price, default currency. */
    public function unitPrice(): float { return $this->unitPrice; }
    /** Unit tax, default currency. */
    public function unitTax(): float { return $this->unitTax; }
    /** @return list<int> sorted, unique, positive */
    public function optionValueIds(): array { return $this->optionValueIds; }
    public function brand(): string { return $this->brand; }
    public function category(): string { return $this->category; }

    /** `variantId` of the payload: the sorted option value ids joined with "-", '' without options. */
    public function variantId(): string
    {
        return implode('-', $this->optionValueIds);
    }
}
