<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Storefront;

/** The session cart as begin_checkout and add_payment_info describe it (session currency). */
final class CartView
{
    private string $currency;

    private float $value;

    /** @var list<array{product: StorefrontProduct, quantity: int}> */
    private array $items;

    /**
     * @param list<array{product: StorefrontProduct, quantity: int}> $items
     */
    public function __construct(string $currency, float $value, array $items)
    {
        $this->currency = strtoupper(trim($currency));
        $this->value = is_finite($value) ? $value : 0.0;
        $this->items = $items;
    }

    public function currency(): string { return $this->currency; }
    public function value(): float { return $this->value; }
    /** @return list<array{product: StorefrontProduct, quantity: int}> */
    public function items(): array { return $this->items; }
}
