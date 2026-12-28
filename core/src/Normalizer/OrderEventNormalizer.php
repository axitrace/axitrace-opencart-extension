<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Normalizer;

use Axitrace\OpenCart\Core\Adapter\ClockInterface;
use Axitrace\OpenCart\Core\Adapter\LoggerInterface;
use Axitrace\OpenCart\Core\Consent\ConsentGate;
use Axitrace\OpenCart\Core\Cost\UnitCostResolver;
use Axitrace\OpenCart\Core\Purchase\OrderData;
use Axitrace\OpenCart\Core\Purchase\OrderLine;
use Axitrace\OpenCart\Core\Support\ErrorText;

/**
 * Builds the server purchase for `POST /v1/plugin/pixel` and the browser purchase of the success
 * page. Pure mapper: no I/O.
 *
 * Keys are those of the AxiTrace Shopware plugin normalizer (tests/fixtures/shopware_payload_keys.txt),
 * so AxiTrace needs no OpenCart-specific code (A26):
 *   { event, eventSalt, event_id, transactionId, orderId, workspace_public_key, source, timestamp,
 *     ip, userAgent, pluginVersion, sdkVersion, userId, sessionId, billingCity, billingCountry,
 *     billingZip, billingState,
 *     data: { client: {email, phone, firstName, lastName}, products: [...], revenue, value,
 *             orderNumber, tax, shipping, valueBasis, grossTotal, shippingNet, linePriceBasis,
 *             taxesIncluded, paymentInfo?: {method},
 *             fbp?, fbc?, ttp?, rdt_uuid?, obref?, <click ids>?, _ga?, ga_session_id?, consent?, url?,
 *             ocVersion, phpVersion, trigger, orderStatusId } }
 *   products[]: { productId, externalId, variantId, sku, name, quantity, price, currency, brand?,
 *                 category?, unitCost?: { amount, currency } }
 *
 * - transactionId / orderId / orderNumber = (string) order_id; the GA4 event id is derived from it.
 * - timestamp = `order.date_added` (shop time zone) in UTC RFC 3339.
 * - every amount is in the order currency (stored amount x `currency_value`).
 * - `grossTotal` (what the buyer paid, shipping included) and `shippingNet` do not depend on the value
 *   basis: AxiTrace reads the order value from them. `linePriceBasis` and `taxesIncluded` say whether
 *   the product prices and the value carry tax, which follows the basis.
 * - `externalId` = `opencart:<product_id>`, `variantId` = sorted option value ids, `sku` = model.
 * - `unitCost` is always computed here; the sender strips it whenever the store has no usable
 *   secret key at the moment of sending (also for a retry).
 */
final class OrderEventNormalizer
{
    public const EVENT = 'transaction.charge';
    public const SOURCE = 'opencart';
    public const SDK_VERSION = 'opencart-1.0';
    public const EXTERNAL_ID_PREFIX = 'opencart:';

    /** Snapshot key => data key, browser ids captured at checkout. */
    private const SNAPSHOT_DATA_KEYS = [
        'fbp' => 'fbp',
        'fbc' => 'fbc',
        'ttp' => 'ttp',
        'rdtUuid' => 'rdt_uuid',
        'obref' => 'obref',
        'ga' => '_ga',
        'gaSession' => 'ga_session_id',
        'landingUrl' => 'url',
    ];

    private PlatformInfo $platform;

    private ClockInterface $clock;

    private UnitCostResolver $costs;

    private LoggerInterface $logger;

    public function __construct(PlatformInfo $platform, ClockInterface $clock, UnitCostResolver $costs, LoggerInterface $logger)
    {
        $this->platform = $platform;
        $this->clock = $clock;
        $this->costs = $costs;
        $this->logger = $logger;
    }

    public static function externalIdFor(int $productId): string
    {
        return $productId > 0 ? self::EXTERNAL_ID_PREFIX . $productId : '';
    }

    /**
     * The server-side purchase.
     *
     * @param array<string, mixed>|null           $snapshot     the order's attribution snapshot
     * @param array<int, array<int, float>>       $productCosts product id => {@see \Axitrace\OpenCart\Core\Cost\ProductCostRepository::forProducts()}
     *
     * @return array<string, mixed>
     */
    public function normalize(
        OrderData $order,
        string $eventId,
        string $publicKey,
        string $basis,
        ?array $snapshot,
        string $trigger,
        int $orderStatusId,
        array $productCosts = []
    ): array {
        $snapshot = $snapshot ?? [];
        $orderId = (string) $order->orderId();

        $data = $this->orderData($order, $basis, $snapshot, $productCosts, true);
        $data['ocVersion'] = $this->platform->ocVersion();
        $data['phpVersion'] = $this->platform->phpVersion();
        $data['trigger'] = $trigger;
        $data['orderStatusId'] = $orderStatusId;

        $customer = $order->customer();

        return [
            'event' => self::EVENT,
            'eventSalt' => $eventId,
            'event_id' => $eventId,
            'transactionId' => $orderId,
            'orderId' => $orderId,
            'workspace_public_key' => $publicKey,
            'source' => self::SOURCE,
            'timestamp' => $this->timestamp($order),
            'ip' => self::string($snapshot, 'clientIp'),
            'userAgent' => self::string($snapshot, 'userAgent'),
            'pluginVersion' => $this->platform->pluginVersion(),
            'sdkVersion' => self::SDK_VERSION,
            'userId' => self::string($snapshot, 'visitorId'),
            'sessionId' => self::string($snapshot, 'sessionId'),
            'billingCity' => $customer->city(),
            'billingCountry' => $customer->countryIso(),
            'billingZip' => $customer->zip(),
            'billingState' => $customer->zoneCode(),
            'data' => $data,
        ];
    }

    /**
     * The browser purchase (`transaction.charge` through the SDK on the success page): the same
     * order data and event id as the server purchase, so whichever arrives first is kept. Never
     * with costs (it travels through the browser), never the IP or user agent, and never the
     * buyer's e-mail, phone or name (`data.client` stays server to server).
     *
     * @param array<string, mixed>|null $snapshot
     *
     * @return array<string, mixed>
     */
    public function browserPurchase(OrderData $order, string $eventId, string $basis, ?array $snapshot): array
    {
        $params = $this->orderData($order, $basis, $snapshot ?? [], [], false);
        // The buyer's e-mail, phone and name travel server to server only, never through the page.
        unset($params['client']);
        $customer = $order->customer();
        $params['eventSalt'] = $eventId;
        $params['transactionId'] = (string) $order->orderId();
        $params['orderId'] = (string) $order->orderId();
        $params['source'] = self::SOURCE;
        $params['shippingAddress'] = [
            'city' => $customer->city(),
            'country' => $customer->countryIso(),
            'state' => $customer->zoneCode(),
            'zip' => $customer->zip(),
        ];

        return $params;
    }

    /**
     * `order.date_added` in UTC, RFC 3339 with a Z suffix; the current time if it is unusable. An
     * invalid shop time zone is logged and read as UTC.
     */
    public function timestamp(OrderData $order): string
    {
        $utc = new \DateTimeZone('UTC');
        try {
            $zone = new \DateTimeZone($order->timezone() !== '' ? $order->timezone() : 'UTC');
        } catch (\Throwable $e) {
            $this->logger->warning(sprintf('order %d: the time zone "%s" is not valid (%s); the order date is read as UTC.', $order->orderId(), substr($order->timezone(), 0, 64), ErrorText::message($e)));
            $zone = $utc;
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $order->dateAdded(), $zone);
        if ($date === false || (int) $date->format('Y') < 2000) {
            $this->logger->warning(sprintf('order %d: its date_added "%s" is unusable; the purchase is dated now.', $order->orderId(), substr($order->dateAdded(), 0, 32)));
            $date = $this->clock->now();
        }

        return $date->setTimezone($utc)->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * @param array<string, mixed>          $snapshot
     * @param array<int, array<int, float>> $productCosts
     *
     * @return array<string, mixed>
     */
    private function orderData(OrderData $order, string $basis, array $snapshot, array $productCosts, bool $withCosts): array
    {
        $currency = $order->currencyCode();
        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            // Never a purchase without its currency: AxiTrace would book it in the workspace currency.
            throw new \RuntimeException(sprintf('order %d: the currency "%s" is not an ISO 4217 code, so the purchase is not sent', $order->orderId(), substr($currency, 0, 16)));
        }

        if (!$order->hasUsableCurrencyValue()) {
            // Never a purchase worth 0: a broken currency rate would book it in AxiTrace as free.
            throw new \RuntimeException(sprintf('order %d: its currency_value is not a positive number, so the purchase is not sent', $order->orderId()));
        }

        $basis = ConversionValueBasis::fromConfigValue($basis);
        $money = ['amount' => OrderAmounts::conversionValue($order, $basis), 'currency' => $currency];
        $rate = $order->currencyValue();

        $products = [];
        foreach ($order->lines() as $line) {
            $product = self::product($line, $currency, $rate, ConversionValueBasis::includesTax($basis));
            if ($withCosts) {
                $unitCost = $this->costs->unitCost($line, $productCosts[$line->productId()] ?? [], $rate);
                if ($unitCost !== null) {
                    $product['unitCost'] = ['amount' => $unitCost, 'currency' => $currency];
                }
            }
            $products[] = $product;
        }

        $customer = $order->customer();
        $data = [
            'client' => [
                'email' => $customer->email(),
                'phone' => $customer->phone(),
                'firstName' => $customer->firstName(),
                'lastName' => $customer->lastName(),
            ],
            'products' => $products,
            'revenue' => $money,
            'value' => $money,
        ];

        foreach (self::SNAPSHOT_DATA_KEYS as $snapshotKey => $dataKey) {
            $value = self::string($snapshot, $snapshotKey);
            if ($value !== '') {
                $data[$dataKey] = $value;
            }
        }

        $clickIds = $snapshot['clickIds'] ?? null;
        if (is_array($clickIds)) {
            foreach ($clickIds as $key => $value) {
                if (is_string($key) && is_string($value) && trim($value) !== '' && array_key_exists($key, ClickIdReader::CLICK_IDS)) {
                    $data[$key] = trim($value);
                }
            }
        }

        $consent = $snapshot['consent'] ?? null;
        if ($consent === ConsentGate::DECISION_GRANTED || $consent === ConsentGate::DECISION_DENIED) {
            $data['consent'] = $consent;
        }

        $data['orderNumber'] = (string) $order->orderId();
        $data['tax'] = OrderAmounts::tax($order);
        $data['shipping'] = OrderAmounts::shippingGross($order);
        $data['valueBasis'] = $basis;
        $data['grossTotal'] = OrderAmounts::gross($order);
        $data['shippingNet'] = OrderAmounts::shippingNet($order);
        $data['linePriceBasis'] = ConversionValueBasis::includesTax($basis) ? 'gross' : 'net';
        $data['taxesIncluded'] = ConversionValueBasis::includesTax($basis);
        if ($order->paymentCode() !== '') {
            $data['paymentInfo'] = ['method' => $order->paymentCode()];
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private static function product(OrderLine $line, string $currency, float $rate, bool $withTax): array
    {
        $product = ['productId' => (string) $line->productId()];
        $externalId = self::externalIdFor($line->productId());
        if ($externalId !== '') {
            $product['externalId'] = $externalId;
        }
        $product['variantId'] = $line->variantId();
        $product['sku'] = $line->model() !== '' ? $line->model() : (string) $line->productId();
        $product['name'] = $line->name();
        $product['quantity'] = (float) $line->quantity();
        $product['price'] = OrderAmounts::unitPrice($line, $rate, $withTax);
        $product['currency'] = $currency;
        if ($line->brand() !== '') {
            $product['brand'] = $line->brand();
        }
        if ($line->category() !== '') {
            $product['category'] = $line->category();
        }

        return $product;
    }

    /**
     * @param array<string, mixed> $source
     */
    private static function string(array $source, string $key): string
    {
        $value = $source[$key] ?? null;

        return is_string($value) ? trim($value) : '';
    }
}
