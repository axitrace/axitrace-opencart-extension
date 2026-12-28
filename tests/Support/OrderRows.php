<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Support;

use Axitrace\OpenCart\Core\Purchase\OrderData;
use Axitrace\OpenCart\Core\Purchase\OrderRowMapper;

/**
 * An order built from the rows OpenCart 3 or 4 stores (every amount a string with 4 decimals),
 * mapped exactly as the adapters map their query results.
 */
final class OrderRows
{
    public const GENERATIONS = [3, 4];

    /**
     * @param list<array{int, float, float}>      $lines  quantity, net unit price, unit tax
     * @param list<array{string, float}>          $totals `order_total` rows between the sub-total and the total: code, value
     */
    public static function map(int $generation, string $currency, float $total, array $lines, array $totals): OrderData
    {
        $order = [
            'order_id' => '9',
            'store_id' => '0',
            'currency_code' => $currency,
            'currency_value' => '1.00000000',
            'total' => self::decimal($total),
            'order_status_id' => '2',
            'date_added' => '2026-11-22 12:00:00',
        ] + ($generation === 3
            ? ['payment_code' => 'cod', 'payment_method' => 'Cash On Delivery']
            : ['payment_method' => '{"code":"cod.cod","name":"Cash On Delivery"}']);

        $products = [];
        foreach ($lines as $i => [$quantity, $price, $tax]) {
            $products[] = [
                'order_product_id' => (string) ($i + 1),
                'product_id' => (string) ($i + 1),
                'name' => 'Product ' . $i,
                'model' => 'M-' . $i,
                'quantity' => (string) $quantity,
                'price' => self::decimal($price),
                'tax' => self::decimal($tax),
            ];
        }

        $rows = [];
        foreach ($totals as [$code, $value]) {
            $rows[] = ['code' => $code, 'value' => self::decimal($value)];
        }
        $rows[] = ['code' => 'total', 'value' => self::decimal($total)];

        return (new OrderRowMapper())->map($order, $products, [], $rows, [], 'UTC');
    }

    private static function decimal(float $amount): string
    {
        return number_format($amount, 4, '.', '');
    }
}
