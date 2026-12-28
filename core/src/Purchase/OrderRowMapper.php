<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Purchase;

/**
 * Maps the raw rows of an OpenCart order (`order`, `order_product`, `order_option`, `order_total`,
 * as both branches store them) into {@see OrderData}. The adapters only run the queries; every
 * rule lives here and is tested on the captured fixtures:
 * - payment code: OpenCart 3 `payment_code`; OpenCart 4 `payment_method` JSON `code` up to the first dot;
 * - tax = sum of the `tax` totals, shipping = the `shipping` total (net);
 * - discount = the `coupon` and `reward` totals (negative rows): the two OpenCart totals that also lower
 *   the `tax` totals. A gift voucher or store credit pays the order and leaves its tax alone;
 * - `order_product.price` / `tax` are per unit;
 * - options: `order_option.product_option_value_id` mapped to the global `option_value_id`
 *   (text, date and file options have 0 and are skipped);
 * - the buyer's address is the payment address, or the shipping address when OpenCart 4 left the
 *   payment address empty (guest checkout without one).
 */
final class OrderRowMapper
{
    /**
     * @param array<string, mixed>       $order    the `order` row
     * @param list<array<string, mixed>> $products `order_product` rows
     * @param list<array<string, mixed>> $options  `order_option` rows
     * @param list<array<string, mixed>> $totals   `order_total` rows
     * @param array<int, int>            $optionValueIdsByProductOptionValue product_option_value_id => option_value_id
     * @param array<int, string>         $countryIsoById country_id => iso_code_2
     * @param array<int, string>         $zoneCodeById   zone_id => code
     */
    public function map(
        array $order,
        array $products,
        array $options,
        array $totals,
        array $optionValueIdsByProductOptionValue,
        string $timezone,
        array $countryIsoById = [],
        array $zoneCodeById = []
    ): OrderData {
        $optionsByLine = [];
        foreach ($options as $option) {
            $pov = self::int($option['product_option_value_id'] ?? 0);
            if ($pov <= 0) {
                continue;
            }
            $optionValueId = $optionValueIdsByProductOptionValue[$pov] ?? 0;
            if ($optionValueId > 0) {
                $optionsByLine[self::int($option['order_product_id'] ?? 0)][] = $optionValueId;
            }
        }

        $lines = [];
        foreach ($products as $product) {
            $orderProductId = self::int($product['order_product_id'] ?? 0);
            $lines[] = new OrderLine(
                $orderProductId,
                self::int($product['product_id'] ?? 0),
                self::text($product['model'] ?? ''),
                html_entity_decode(self::text($product['name'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                self::int($product['quantity'] ?? 0),
                self::float($product['price'] ?? 0),
                self::float($product['tax'] ?? 0),
                $optionsByLine[$orderProductId] ?? []
            );
        }

        $tax = 0.0;
        $shipping = 0.0;
        $discount = 0.0;
        foreach ($totals as $total) {
            $code = self::text($total['code'] ?? '');
            if ($code === 'tax') {
                $tax += self::float($total['value'] ?? 0);
            } elseif ($code === 'shipping') {
                $shipping += self::float($total['value'] ?? 0);
            } elseif ($code === 'coupon' || $code === 'reward') {
                $discount -= self::float($total['value'] ?? 0);
            }
        }

        $prefix = self::text($order['payment_city'] ?? '') === '' && self::text($order['payment_postcode'] ?? '') === '' ? 'shipping_' : 'payment_';
        $countryId = self::int($order[$prefix . 'country_id'] ?? 0);
        $zoneId = self::int($order[$prefix . 'zone_id'] ?? 0);
        $customer = new OrderCustomer(
            self::text($order['email'] ?? ''),
            self::text($order['telephone'] ?? ''),
            self::text($order['firstname'] ?? ''),
            self::text($order['lastname'] ?? ''),
            self::text($order[$prefix . 'city'] ?? ''),
            self::text($order[$prefix . 'postcode'] ?? ''),
            $countryIsoById[$countryId] ?? '',
            $zoneCodeById[$zoneId] ?? ''
        );

        return new OrderData(
            self::int($order['order_id'] ?? 0),
            self::int($order['store_id'] ?? 0),
            self::int($order['customer_group_id'] ?? 0),
            self::text($order['currency_code'] ?? ''),
            self::float($order['currency_value'] ?? 1),
            self::float($order['total'] ?? 0),
            $tax,
            $shipping,
            self::paymentCode($order),
            self::int($order['order_status_id'] ?? 0),
            self::text($order['date_added'] ?? ''),
            $timezone,
            $customer,
            $lines,
            self::text($order['ip'] ?? ''),
            self::text($order['forwarded_ip'] ?? ''),
            self::text($order['user_agent'] ?? ''),
            $discount
        );
    }

    /**
     * The payment extension code: OpenCart 3 `payment_code`, OpenCart 4 `payment_method.code` up to
     * the first dot (`cod.cod` -> `cod`). Accepts the `order` row and the `addOrder` arguments.
     *
     * @param array<string, mixed> $order
     */
    public static function paymentCode(array $order): string
    {
        $code = self::text($order['payment_code'] ?? '');
        if ($code === '') {
            $method = $order['payment_method'] ?? null;
            if (is_string($method)) {
                $decoded = json_decode($method, true);
                $method = is_array($decoded) ? $decoded : null;
            }
            if (is_array($method) && isset($method['code']) && is_string($method['code'])) {
                $code = $method['code'];
            }
        }

        return strtolower(trim(explode('.', $code)[0]));
    }

    /**
     * The option value ids of every product of the `addOrder` arguments, in order (A10, T1
     * finding 3): `products[].option[].option_value_id`, text-like options (0) skipped.
     *
     * @param array<string, mixed> $orderData the first argument of `addOrder`
     *
     * @return list<array{productId: int, optionValueIds: list<int>}>
     */
    public static function lineOptionsFromOrderData(array $orderData): array
    {
        $products = $orderData['products'] ?? null;
        if (!is_array($products)) {
            return [];
        }

        $lines = [];
        foreach (array_values($products) as $product) {
            if (!is_array($product)) {
                continue;
            }
            $ids = [];
            $options = $product['option'] ?? [];
            if (is_array($options)) {
                foreach ($options as $option) {
                    $id = is_array($option) ? self::int($option['option_value_id'] ?? 0) : 0;
                    if ($id > 0) {
                        $ids[] = $id;
                    }
                }
            }
            $lines[] = ['productId' => self::int($product['product_id'] ?? 0), 'optionValueIds' => $ids];
        }

        return $lines;
    }

    /**
     * @param mixed $value
     */
    private static function int($value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    /**
     * @param mixed $value
     */
    private static function float($value): float
    {
        return is_numeric($value) ? (float) $value : 0.0;
    }

    /**
     * @param mixed $value
     */
    private static function text($value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }
}
