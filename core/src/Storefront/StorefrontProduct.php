<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Storefront;

/** A product as the storefront shows it: price in the session currency, including tax when the shop displays it. */
final class StorefrontProduct
{
    private int $productId;
    private string $name;
    private string $model;
    private float $price;
    private string $brand;
    private string $category;
    /** @var list<int> */
    private array $optionValueIds;

    /**
     * @param list<int> $optionValueIds
     */
    public function __construct(int $productId, string $name, string $model, float $price, string $brand = '', string $category = '', array $optionValueIds = [])
    {
        $ids = array_values(array_unique(array_filter($optionValueIds, static function (int $id): bool {
            return $id > 0;
        })));
        sort($ids);
        $this->productId = $productId;
        $this->name = trim($name);
        $this->model = trim($model);
        $this->price = is_finite($price) ? $price : 0.0;
        $this->brand = trim($brand);
        $this->category = trim($category);
        $this->optionValueIds = $ids;
    }

    public function productId(): int { return $this->productId; }
    public function name(): string { return $this->name; }
    public function model(): string { return $this->model; }
    public function price(): float { return $this->price; }
    public function brand(): string { return $this->brand; }
    public function category(): string { return $this->category; }
    /** @return list<int> */
    public function optionValueIds(): array { return $this->optionValueIds; }

    public function variantId(): string
    {
        return implode('-', $this->optionValueIds);
    }

    /**
     * The line shape every AxiTrace destination reads (Shopware, PrestaShop, Magento parity).
     *
     * @return array<string, mixed>
     */
    public function line(int $quantity, string $currency): array
    {
        $line = [
            'id' => (string) $this->productId,
            'productId' => (string) $this->productId,
            'variantId' => $this->variantId(),
            'name' => $this->name,
            'price' => round($this->price, 2),
            'currency' => $currency,
            'quantity' => $quantity,
            'sku' => $this->model !== '' ? $this->model : (string) $this->productId,
        ];
        if ($this->category !== '') {
            $line['category'] = $this->category;
        }
        if ($this->brand !== '') {
            $line['brand'] = $this->brand;
        }

        return $line;
    }
}
