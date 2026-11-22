<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Normalizer;

use Axitrace\OpenCart\Core\Purchase\OrderData;
use Axitrace\OpenCart\Core\Purchase\OrderLine;

/**
 * The money of one order in the ORDER currency (every stored amount x `currency_value`), rounded
 * to cents and never negative. OpenCart keeps the shipping total net and puts its tax into the
 * `tax` totals together with the product tax, so the shipping tax is the tax total minus the
 * products' tax. Pure.
 */
final class OrderAmounts
{
    private function __construct()
    {
    }

    public static function gross(OrderData $order): float
    {
        return self::money($order->total() * $order->currencyValue());
    }

    public static function tax(OrderData $order): float
    {
        return self::money($order->taxTotal() * $order->currencyValue());
    }

    public static function shippingNet(OrderData $order): float
    {
        return self::money($order->shippingTotal() * $order->currencyValue());
    }

    public static function shippingGross(OrderData $order): float
    {
        $productTax = 0.0;
        foreach ($order->lines() as $line) {
            $productTax += $line->unitTax() * $line->quantity();
        }
        $shippingTax = max(0.0, $order->taxTotal() - $productTax);

        return self::money(($order->shippingTotal() + $shippingTax) * $order->currencyValue());
    }

    /** Same arithmetic as the Shopware plugin's ConversionValueResolver; never negative. */
    public static function conversionValue(OrderData $order, string $basis): float
    {
        $gross = self::gross($order);
        switch ($basis) {
            case ConversionValueBasis::GROSS_EXCL_SHIPPING:
                return self::money($gross - self::shippingGross($order));
            case ConversionValueBasis::NET_TOTAL:
                return self::money($gross - self::tax($order));
            case ConversionValueBasis::NET_EXCL_SHIPPING:
                return self::money($gross - self::tax($order) - self::shippingNet($order));
            default:
                return $gross;
        }
    }

    /** Unit price of a line in the order currency, gross or net. */
    public static function unitPrice(OrderLine $line, float $currencyValue, bool $withTax): float
    {
        return self::money(($line->unitPrice() + ($withTax ? $line->unitTax() : 0.0)) * $currencyValue);
    }

    /**
     * @throws \RuntimeException for a non-finite amount: a broken order must fail visibly, never report 0
     */
    public static function money(float $amount): float
    {
        if (!is_finite($amount)) {
            throw new \RuntimeException('An order amount is not a finite number.');
        }

        return max(0.0, round($amount, 2));
    }
}
