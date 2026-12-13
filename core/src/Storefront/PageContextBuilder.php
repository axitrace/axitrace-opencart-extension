<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Storefront;

/**
 * The non-personal page context of the config block (pageType from the route; the product on a
 * product page, the category, the search term). Identical routes on OpenCart 3 and 4 (OpenCart 4
 * method separators after a dot are ignored).
 */
final class PageContextBuilder
{
    public const ROUTE_TYPES = [
        'common/home' => 'home',
        'product/product' => 'product',
        'product/category' => 'category',
        'product/search' => 'search',
        'product/manufacturer' => 'brand',
        'product/special' => 'category',
        'checkout/cart' => 'cart',
        'checkout/checkout' => 'checkout',
        'checkout/success' => 'success',
    ];

    public static function pageType(string $route): string
    {
        $route = strtolower(trim(explode('.', explode('|', $route)[0])[0]));
        if ($route === '') {
            return 'home';
        }

        return self::ROUTE_TYPES[$route] ?? 'page';
    }

    /**
     * A checkout page, also one a checkout module renders under its own route (a one-page or quick
     * checkout takes over `checkout/checkout` or links to `extension/<module>/checkout`): any route
     * naming a checkout that is not the cart, the success or failure page or the gift voucher.
     */
    public static function isCheckoutPage(string $route): bool
    {
        $route = strtolower(trim($route));

        return strpos($route, 'checkout') !== false && preg_match('/cart|success|failure|voucher/', $route) !== 1;
    }

    /**
     * @return array<string, mixed>
     */
    public function build(string $route, string $currency, ?StorefrontProduct $product = null, ?int $categoryId = null, string $categoryName = '', string $searchTerm = ''): array
    {
        $type = self::pageType($route);
        $context = ['pageType' => $type, 'currency' => strtoupper(trim($currency))];

        if ($type === 'product' && $product !== null && $product->productId() > 0) {
            $context['product'] = $product->line(1, $context['currency']);
        }
        if ($type === 'category' && $categoryId !== null && $categoryId > 0) {
            $context['category'] = ['id' => (string) $categoryId, 'name' => trim($categoryName)];
        }
        if ($type === 'search') {
            $term = trim($searchTerm);
            if ($term !== '') {
                $context['searchTerm'] = function_exists('mb_substr') ? mb_substr($term, 0, 100) : substr($term, 0, 100);
            }
        }

        return $context;
    }
}
