<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Storefront;

use Axitrace\OpenCart\Core\Normalizer\OrderEventNormalizer;

/**
 * The storefront events the core controller events push into the outbox: add to cart (cart add
 * succeeded), begin_checkout (`checkout/checkout` before) and add_payment_info (payment method
 * saved). Product and cart data only, never anything about the customer.
 */
final class OutboxEventFactory
{
    public const ADD_TO_CART = 'product.addToCart';
    public const BEGIN_CHECKOUT = 'begin_checkout';
    public const ADD_PAYMENT_INFO = 'add_payment_info';

    /**
     * @return array<string, mixed>
     */
    public function addToCart(StorefrontProduct $product, int $quantity, string $currency): array
    {
        $quantity = max(1, $quantity);
        $line = $product->line($quantity, strtoupper($currency));
        $data = $line;
        $data['value'] = round($product->price() * $quantity, 2);
        $data['products'] = [$line];
        $data['source'] = OrderEventNormalizer::SOURCE;

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    public function beginCheckout(CartView $cart): array
    {
        return $this->cartData($cart);
    }

    /**
     * @return array<string, mixed>
     */
    public function paymentInfo(CartView $cart, string $paymentCode): array
    {
        $data = $this->cartData($cart);
        $code = strtolower(trim(explode('.', $paymentCode)[0]));
        if (preg_match('/^[a-z0-9_]{1,64}$/', $code) === 1) {
            // The key the SDK passes through and ingestion stores (track_handler.go reads
            // params["payment_type"]); a camelCase key reached ClickHouse as an empty payment_type.
            $data['payment_type'] = $code;
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function cartData(CartView $cart): array
    {
        $products = [];
        $count = 0;
        foreach ($cart->items() as $item) {
            $quantity = max(1, $item['quantity']);
            $products[] = $item['product']->line($quantity, $cart->currency());
            $count += $quantity;
        }

        return [
            'value' => round($cart->value(), 2),
            'currency' => $cart->currency(),
            'itemCount' => $count,
            'products' => $products,
            'source' => OrderEventNormalizer::SOURCE,
        ];
    }
}
