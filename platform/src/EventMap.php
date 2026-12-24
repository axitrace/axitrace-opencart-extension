<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Platform;

use Axitrace\OpenCart\Core\Install\SchemaInstaller;

/**
 * Every OpenCart event the extension registers (codes `axitrace_*`), per branch, as observed on the
 * T1 matrix (claude-work/opencart-fixture-findings.md):
 * - OpenCart 4.0.2.x builds model triggers as `route/method`, 4.1.x as `route.method`: both forms
 *   are registered, only one can match on a given version;
 * - the OpenCart 4 header fallback uses the wildcard `catalog/view/*common/header/after` only (it
 *   also matches the plain route; on 4.0.2.x a theme may rewrite the route before the view);
 * - a Return can be created with a refund action directly, so `addReturn` is registered next to
 *   `editReturn`;
 * - the search page's view gets no number of results and, on OpenCart 4, only the HTML of the tiles,
 *   so the count and the tiles have events of their own.
 * An event added here reaches updated shops only with a higher {@see SchemaInstaller::SCHEMA_VERSION}
 * ({@see EventRegistrar}).
 * Handler methods live in `extension/axitrace/event` of the catalog or admin application.
 */
final class EventMap
{
    /**
     * @return list<array{code: string, trigger: string, method: string}>
     */
    public static function openCart3(): array
    {
        return [
            ['code' => 'axitrace_header', 'trigger' => 'catalog/view/common/header/after', 'method' => 'header'],
            ['code' => 'axitrace_search', 'trigger' => 'catalog/view/*product/search/after', 'method' => 'searchPage'],
            ['code' => 'axitrace_search_total', 'trigger' => 'catalog/model/catalog/product/getTotalProducts/after', 'method' => 'searchTotal'],
            ['code' => 'axitrace_cart_add', 'trigger' => 'catalog/controller/checkout/cart/add/after', 'method' => 'cartAdd'],
            ['code' => 'axitrace_checkout', 'trigger' => 'catalog/controller/checkout/checkout/before', 'method' => 'checkoutBegin'],
            ['code' => 'axitrace_payment', 'trigger' => 'catalog/controller/checkout/payment_method/save/after', 'method' => 'paymentSave'],
            ['code' => 'axitrace_success', 'trigger' => 'catalog/controller/checkout/success/before', 'method' => 'successBefore'],
            ['code' => 'axitrace_order_add', 'trigger' => 'catalog/model/checkout/order/addOrder/after', 'method' => 'orderAdd'],
            ['code' => 'axitrace_history', 'trigger' => 'catalog/model/checkout/order/addOrderHistory/after', 'method' => 'history'],
            ['code' => 'axitrace_product_form', 'trigger' => 'admin/view/catalog/product_form/after', 'method' => 'productForm'],
            ['code' => 'axitrace_product_add', 'trigger' => 'admin/model/catalog/product/addProduct/after', 'method' => 'productAdd'],
            ['code' => 'axitrace_product_edit', 'trigger' => 'admin/model/catalog/product/editProduct/after', 'method' => 'productEdit'],
            ['code' => 'axitrace_product_delete', 'trigger' => 'admin/model/catalog/product/deleteProduct/after', 'method' => 'productDelete'],
            ['code' => 'axitrace_return_add', 'trigger' => 'admin/model/sale/return/addReturn/after', 'method' => 'returnAdd'],
            ['code' => 'axitrace_return_edit', 'trigger' => 'admin/model/sale/return/editReturn/after', 'method' => 'returnEdit'],
        ];
    }

    /**
     * @return list<array{code: string, trigger: string, method: string}>
     */
    public static function openCart4(): array
    {
        $events = [
            ['code' => 'axitrace_header', 'trigger' => 'catalog/view/*common/header/after', 'method' => 'header'],
            ['code' => 'axitrace_search', 'trigger' => 'catalog/view/*product/search/after', 'method' => 'searchPage'],
            ['code' => 'axitrace_search_tile', 'trigger' => 'catalog/controller/product/thumb/after', 'method' => 'searchTile'],
            ['code' => 'axitrace_cart_add', 'trigger' => 'catalog/controller/checkout/cart.add/after', 'method' => 'cartAdd'],
            ['code' => 'axitrace_checkout', 'trigger' => 'catalog/controller/checkout/checkout/before', 'method' => 'checkoutBegin'],
            ['code' => 'axitrace_payment', 'trigger' => 'catalog/controller/checkout/payment_method.save/after', 'method' => 'paymentSave'],
            ['code' => 'axitrace_success', 'trigger' => 'catalog/controller/checkout/success/before', 'method' => 'successBefore'],
            ['code' => 'axitrace_product_form', 'trigger' => 'admin/view/catalog/product_form/after', 'method' => 'productForm'],
        ];
        $models = [
            ['axitrace_order_add', 'catalog/model/checkout/order', 'addOrder', 'orderAdd'],
            ['axitrace_order_edit', 'catalog/model/checkout/order', 'editOrder', 'orderEdit'],
            ['axitrace_history', 'catalog/model/checkout/order', 'addHistory', 'history'],
            ['axitrace_search_total', 'catalog/model/catalog/product', 'getTotalProducts', 'searchTotal'],
            ['axitrace_product_add', 'admin/model/catalog/product', 'addProduct', 'productAdd'],
            ['axitrace_product_edit', 'admin/model/catalog/product', 'editProduct', 'productEdit'],
            ['axitrace_product_delete', 'admin/model/catalog/product', 'deleteProduct', 'productDelete'],
            ['axitrace_return_add', 'admin/model/sale/returns', 'addReturn', 'returnAdd'],
            ['axitrace_return_edit', 'admin/model/sale/returns', 'editReturn', 'returnEdit'],
        ];
        foreach ($models as $model) {
            $events[] = ['code' => $model[0] . '_402', 'trigger' => $model[1] . '/' . $model[2] . '/after', 'method' => $model[3]];
            $events[] = ['code' => $model[0] . '_41', 'trigger' => $model[1] . '.' . $model[2] . '/after', 'method' => $model[3]];
        }

        return $events;
    }

    /**
     * @return list<array{code: string, trigger: string, method: string}>
     */
    public static function forBranch(bool $openCart4): array
    {
        return $openCart4 ? self::openCart4() : self::openCart3();
    }

    /** The handler route: `extension/axitrace/event/<method>` (OC3) or `extension/axitrace/event.<method>` (OC4). */
    public static function action(bool $openCart4, string $method): string
    {
        return 'extension/axitrace/event' . ($openCart4 ? '.' : '/') . $method;
    }

    /**
     * Every code, for uninstall (deleteEventByCode).
     *
     * @return list<string>
     */
    public static function codes(bool $openCart4): array
    {
        return array_values(array_unique(array_column(self::forBranch($openCart4), 'code')));
    }
}
