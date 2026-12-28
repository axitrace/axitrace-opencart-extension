<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Purchase;

/**
 * An OpenCart order as the purchase and refund pipeline needs it, built by the adapter's order
 * reader (the only place reading the order tables). Totals are in the shop's DEFAULT currency, as
 * OpenCart stores them; `currencyValue` converts them into the order currency `currencyCode`.
 * `dateAdded` is the raw `order.date_added`, in the shop's time zone `timezone`.
 */
final class OrderData
{
    private int $orderId;
    private int $storeId;
    private int $customerGroupId;
    private string $currencyCode;
    private float $currencyValue;
    private float $total;
    private float $taxTotal;
    private float $shippingTotal;
    private string $paymentCode;
    private int $orderStatusId;
    private string $dateAdded;
    private string $timezone;
    private OrderCustomer $customer;
    /** @var list<OrderLine> */
    private array $lines;
    private string $ip;
    private string $forwardedIp;
    private string $userAgent;
    private float $discountTotal;

    /**
     * @param float          $total         `order.total` (gross)
     * @param float          $taxTotal      sum of the `order_total` rows with code `tax`
     * @param float          $shippingTotal the `order_total` row with code `shipping` (net)
     * @param string         $paymentCode   OpenCart 3 `payment_code`, OpenCart 4 `payment_method.code` up to the first dot
     * @param list<OrderLine> $lines
     * @param float          $discountTotal net amount taken off by the `coupon` and `reward` rows, as a positive number
     */
    public function __construct(
        int $orderId,
        int $storeId,
        int $customerGroupId,
        string $currencyCode,
        float $currencyValue,
        float $total,
        float $taxTotal,
        float $shippingTotal,
        string $paymentCode,
        int $orderStatusId,
        string $dateAdded,
        string $timezone,
        OrderCustomer $customer,
        array $lines,
        string $ip = '',
        string $forwardedIp = '',
        string $userAgent = '',
        float $discountTotal = 0.0
    ) {
        $this->orderId = $orderId;
        $this->storeId = $storeId;
        $this->customerGroupId = $customerGroupId;
        $this->currencyCode = strtoupper(trim($currencyCode));
        $this->currencyValue = $currencyValue;
        $this->total = $total;
        $this->taxTotal = $taxTotal;
        $this->shippingTotal = $shippingTotal;
        $this->paymentCode = strtolower(trim($paymentCode));
        $this->orderStatusId = $orderStatusId;
        $this->dateAdded = trim($dateAdded);
        $this->timezone = trim($timezone);
        $this->customer = $customer;
        $this->lines = $lines;
        $this->ip = trim($ip);
        $this->forwardedIp = trim($forwardedIp);
        $this->userAgent = trim($userAgent);
        $this->discountTotal = $discountTotal;
    }

    public function orderId(): int { return $this->orderId; }
    public function storeId(): int { return $this->storeId; }
    public function customerGroupId(): int { return $this->customerGroupId; }
    public function currencyCode(): string { return $this->currencyCode; }
    /** Order currency units per unit of the default currency, as stored (see {@see hasUsableCurrencyValue()}). */
    public function currencyValue(): float
    {
        return $this->currencyValue;
    }

    /** False for 0, a negative or a non-finite rate: no amount of the order can be reported then. */
    public function hasUsableCurrencyValue(): bool
    {
        return is_finite($this->currencyValue) && $this->currencyValue > 0.0;
    }
    public function total(): float { return $this->total; }
    public function taxTotal(): float { return $this->taxTotal; }
    public function shippingTotal(): float { return $this->shippingTotal; }
    public function discountTotal(): float { return $this->discountTotal; }
    public function paymentCode(): string { return $this->paymentCode; }
    public function orderStatusId(): int { return $this->orderStatusId; }
    public function dateAdded(): string { return $this->dateAdded; }
    public function timezone(): string { return $this->timezone; }
    public function customer(): OrderCustomer { return $this->customer; }
    /** @return list<OrderLine> */
    public function lines(): array { return $this->lines; }
    public function ip(): string { return $this->ip; }
    public function forwardedIp(): string { return $this->forwardedIp; }
    public function userAgent(): string { return $this->userAgent; }

    /**
     * The order with the option value ids captured at `addOrder` (the order tables keep only
     * `product_option_value_id`, which OpenCart rewrites on every product save). Lines match by
     * position and product id; a line without a captured entry keeps the reader's ids.
     *
     * @param list<array{productId: int, optionValueIds: list<int>}> $captured
     */
    public function withCapturedOptions(array $captured): self
    {
        $copy = clone $this;
        $lines = [];
        foreach ($this->lines as $i => $line) {
            $entry = $captured[$i] ?? null;
            if ($entry !== null && $entry['productId'] === $line->productId()) {
                $line = new OrderLine($line->orderProductId(), $line->productId(), $line->model(), $line->name(), $line->quantity(), $line->unitPrice(), $line->unitTax(), $entry['optionValueIds'], $line->brand(), $line->category());
            }
            $lines[] = $line;
        }
        $copy->lines = $lines;

        return $copy;
    }

    /** The gross order total in the order currency: what the buyer paid. */
    public function grossTotalInOrderCurrency(): float
    {
        return $this->total * $this->currencyValue();
    }
}
