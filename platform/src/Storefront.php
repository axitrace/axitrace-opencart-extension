<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Platform;

use Axitrace\OpenCart\Core\Consent\NativeCookieGate;
use Axitrace\OpenCart\Core\Purchase\OrderRowMapper;
use Axitrace\OpenCart\Core\Storefront\CartChanges;
use Axitrace\OpenCart\Core\Storefront\CartView;
use Axitrace\OpenCart\Core\Storefront\HeaderRenderer;
use Axitrace\OpenCart\Core\Storefront\OutboxEventFactory;
use Axitrace\OpenCart\Core\Storefront\PageContextBuilder;
use Axitrace\OpenCart\Core\Storefront\SearchContextBlock;
use Axitrace\OpenCart\Core\Storefront\StatusResponder;
use Axitrace\OpenCart\Core\Storefront\StorefrontProduct;
use Axitrace\OpenCart\Core\Version;
use Axitrace\OpenCart\Core\Domain\DomainProof;
use Axitrace\OpenCart\Core\Retry\CronResponder;
use Axitrace\OpenCart\Core\Support\ErrorText;

/**
 * The catalog side of both branches: the analytics block (L1), the header fallback (L2), the
 * controller and model events feeding the outbox and the purchase pipeline, and the status, cron
 * and proof routes. Every method returns normally whatever happens: a failure is logged and
 * recorded for the admin page, never thrown into OpenCart's checkout.
 */
final class Storefront
{
    public const FAILURE_CODE = 'storefront_event';

    private Services $services;

    public function __construct(Services $services)
    {
        $this->services = $services;
    }

    /** L1: the block for OpenCart's header analytics loop ('' when tracking is off). */
    public function analyticsBlock(): string
    {
        $block = $this->guarded('analytics block', function (): string {
            return $this->block();
        }, '');
        $this->pageWork();

        return $block;
    }

    /** L2 (header view after-event): inserts the block when the theme's header has none, then schedules the lazy work. */
    public function header(string $output): string
    {
        $result = $this->guarded('header', function () use ($output): string {
            return HeaderRenderer::inject($output, HeaderRenderer::contains($output) ? '' : $this->block());
        }, $output);
        $this->pageWork();
        $this->lazyWork(true);

        return $result;
    }

    /**
     * Once per rendered page: additions to the cart since the previous request (any theme's add to
     * cart route), and begin_checkout on a checkout page whose controller a checkout module took
     * over (the `checkout/checkout` before-event never ran).
     */
    private function pageWork(): void
    {
        if (!$this->services->firstTime('page work')) {
            return;
        }
        $this->syncCart();
        $this->guarded('begin checkout', function (): void {
            $route = (new OcRequest($this->services->oc('request')))->route();
            if (PageContextBuilder::isCheckoutPage($route)) {
                $this->pushBeginCheckout();
            }
        });
    }

    /**
     * Theme-agnostic add to cart: every line whose quantity grew since the session's cart snapshot
     * goes to the outbox. Runs on every rendered page, every status poll and after OpenCart's own
     * `checkout/cart.add`.
     *
     * @return bool whether the session held a snapshot to compare with
     */
    private function syncCart(): bool
    {
        return $this->guarded('cart change', function (): bool {
            $cart = $this->services->oc('cart');
            $session = $this->services->oc('session');
            if ($cart === null || $session === null) {
                return false;
            }
            $items = $this->cartProducts();
            $quantities = [];
            foreach ($items as $item) {
                $quantities[$item['key']] = ($quantities[$item['key']] ?? 0) + $item['quantity'];
            }
            $previous = $session->data[CartChanges::SESSION_KEY] ?? null;
            $changes = CartChanges::compare($previous, $this->cartOwner(), $quantities);
            $session->data[CartChanges::SESSION_KEY] = $changes->snapshot();
            if ($changes->additions() === [] || !$this->enabled()) {
                return is_array($previous);
            }
            $currency = $this->currency();
            foreach ($changes->additions() as $key => $added) {
                foreach ($items as $item) {
                    if ($item['key'] === $key) {
                        $this->services->outbox()->push(OutboxEventFactory::ADD_TO_CART, $this->services->outboxEvents()->addToCart($item['product'], $added, $currency));
                        break;
                    }
                }
            }

            return true;
        }, false);
    }

    private function cartOwner(): string
    {
        $customer = $this->services->oc('customer');
        if ($customer !== null && $customer->isLogged()) {
            return 'customer:' . (int) $customer->getId();
        }

        return 'guest';
    }

    /** OpenCart's own add to cart: the cart change, or the posted product when the session had no snapshot yet. */
    public function cartAdd(): void
    {
        if ($this->syncCart()) {
            return;
        }
        $this->guarded('add to cart', function (): void {
            $json = json_decode((string) $this->services->oc('response')->getOutput(), true);
            if (!is_array($json) || !isset($json['success']) || isset($json['error'])) {
                return;
            }
            $request = new OcRequest($this->services->oc('request'));
            $post = $request->post();
            $productId = (int) ($post['product_id'] ?? 0);
            if ($productId <= 0 || !$this->enabled()) {
                return;
            }
            $quantity = max(1, (int) ($post['quantity'] ?? 1));
            $product = null;
            foreach ($this->cartProducts() as $item) {
                if ($item['product']->productId() === $productId) {
                    $product = $item['product'];
                }
            }
            if ($product === null) {
                return;
            }
            $this->services->outbox()->push(OutboxEventFactory::ADD_TO_CART, $this->services->outboxEvents()->addToCart($product, $quantity, $this->currency()));
        });
    }

    public function checkoutBegin(): void
    {
        $this->guarded('begin checkout', function (): void {
            $this->pushBeginCheckout();
        });
    }

    /** begin_checkout once per request: the `checkout/checkout` before-event and the checkout page header both ask. */
    private function pushBeginCheckout(): void
    {
        if (!$this->enabled() || !$this->services->oc('cart')->hasProducts() || !$this->services->firstTime('begin checkout')) {
            return;
        }
        $this->services->outbox()->push(OutboxEventFactory::BEGIN_CHECKOUT, $this->services->outboxEvents()->beginCheckout($this->cart()));
    }

    public function paymentSave(): void
    {
        $this->guarded('payment method', function (): void {
            $json = json_decode((string) $this->services->oc('response')->getOutput(), true);
            if (is_array($json) && isset($json['error'])) {
                return;
            }
            $session = $this->services->oc('session');
            $code = $session->data['payment_method']['code'] ?? '';
            if (!is_string($code) || $code === '' || !$this->enabled() || !$this->services->oc('cart')->hasProducts()) {
                return;
            }
            $this->services->outbox()->push(OutboxEventFactory::ADD_PAYMENT_INFO, $this->services->outboxEvents()->paymentInfo($this->cart(), $code));
        });
    }

    /** `checkout/success` before: the browser purchase, while the session still holds the order id. */
    public function successBefore(): void
    {
        $this->guarded('success page', function (): void {
            $orderId = (int) ($this->services->oc('session')->data['order_id'] ?? 0);
            if ($orderId <= 0) {
                return;
            }
            $item = $this->services->browserPurchase()->forOrder($orderId);
            if ($item !== null) {
                $this->services->outbox()->push($item['event'], $item['data'], $item['eventSalt']);
            }
        });
    }

    /**
     * `addOrder/after`: args [order data], output = the new order id.
     *
     * @param array<int, mixed> $args
     * @param mixed             $output
     */
    public function orderAdd(array $args, $output): void
    {
        $this->guarded('order snapshot', function () use ($args, $output): void {
            $data = isset($args[0]) && is_array($args[0]) ? $args[0] : [];
            $orderId = is_numeric($output) ? (int) $output : 0;
            if ($orderId <= 0 || $data === []) {
                return;
            }
            $this->services->snapshots()->onOrderAdded(
                $orderId,
                (int) ($data['store_id'] ?? 0),
                new OcRequest($this->services->oc('request')),
                OrderRowMapper::lineOptionsFromOrderData($data)
            );
        });
    }

    /**
     * OpenCart 4 `editOrder/after` (args [order id, order data]): refreshes the snapshot of an
     * unclaimed order when the buyer confirms the checkout again.
     *
     * @param array<int, mixed> $args
     */
    public function orderEdit(array $args): void
    {
        $this->guarded('order snapshot', function () use ($args): void {
            $request = new OcRequest($this->services->oc('request'));
            if (strpos($request->route(), 'checkout/') !== 0) {
                return; // an admin or API edit: the request is not the buyer's
            }
            $orderId = isset($args[0]) && is_numeric($args[0]) ? (int) $args[0] : 0;
            $data = isset($args[1]) && is_array($args[1]) ? $args[1] : [];
            if ($orderId <= 0 || $data === []) {
                return;
            }
            $this->services->snapshots()->onOrderEdited($orderId, (int) ($data['store_id'] ?? 0), $request, OrderRowMapper::lineOptionsFromOrderData($data));
        });
    }

    /**
     * Order history after-event: args [order id, order status id, ...] (strings on OpenCart 3,
     * ints on 4; T1 finding 6).
     *
     * @param array<int, mixed> $args
     */
    public function history(array $args): void
    {
        $this->guarded('order history', function () use ($args): void {
            $orderId = isset($args[0]) && is_numeric($args[0]) ? (int) $args[0] : 0;
            $statusId = isset($args[1]) && is_numeric($args[1]) ? (int) $args[1] : 0;
            if ($orderId > 0) {
                $this->services->purchases()->onHistory($orderId, $statusId);
            }
        });
    }

    /**
     * `getTotalProducts/after`: args [filter data], output = the number of products.
     *
     * @param array<int, mixed> $args
     * @param mixed             $output
     */
    public function searchTotal(array $args, $output): void
    {
        $this->guarded('search total', function () use ($args, $output): void {
            $search = $this->services->searchResults();
            if ($search !== null) {
                $search->counted($args[0] ?? null, $output);
            }
        });
    }

    /**
     * OpenCart 4 `product/thumb/after`: args [product data], output = the tile's HTML.
     *
     * @param array<int, mixed> $args
     * @param mixed             $output
     */
    public function searchTile(array $args, $output): void
    {
        $this->guarded('search result', function () use ($args, $output): void {
            $search = $this->services->searchResults();
            if ($search !== null) {
                $search->tile($args[0] ?? null, $output);
            }
        });
    }

    /**
     * `product/search` view after-event: the page with the search context the AxiTrace SDK reads.
     *
     * @param array<string, mixed> $data the view's data
     */
    public function searchPage(array $data, string $output): string
    {
        return $this->guarded('search page', function () use ($data, $output): string {
            $search = $this->services->searchResults();
            if ($search === null || !$this->enabled()) {
                return $output;
            }
            $products = $data['products'] ?? null;
            // The search itself is known without a readable list: only the products are left out then.
            $items = $this->guarded('search results', static function () use ($search, $products): array {
                return $search->items($products);
            });

            return SearchContextBlock::inject($output, SearchContextBlock::render($search->term(), $search->total($products), $items));
        }, $output);
    }

    /**
     * The status route body; the controller sends {@see StatusResponder::HEADERS}.
     *
     * The storefront script asks for it on every page and after every cart request, so it can run
     * next to the shopper's own request. It sends no cookie: on a page from a page cache a new
     * visitor has no session yet, and OpenCart's cookie on this answer would replace the session
     * that has just received the cart. And it leaves the rest of the session as others wrote it.
     */
    public function status(): string
    {
        if (!headers_sent()) {
            header_remove('Set-Cookie');
        }
        $session = $this->services->oc('session');
        $cartAtStart = $session->data[CartChanges::SESSION_KEY] ?? null;
        $this->syncCart();
        $offered = $this->waitingSalts();

        $body = $this->guarded('status', function (): string {
            $customer = $this->services->oc('customer');
            $groupId = $customer !== null && $customer->isLogged() ? (int) $customer->getGroupId() : null;

            return $this->services->status()->body($this->services->storeId(), $groupId, $this->services->outbox());
        }, StatusResponder::FALLBACK_BODY);

        $this->guarded('status session', function () use ($session, $offered, $cartAtStart): void {
            if ($session !== null) {
                (new OcSession($session))->keepWhatOthersWrote(array_values(array_diff($offered, $this->waitingSalts())), $cartAtStart);
            }
        });

        return $body;
    }

    /** @return list<string> */
    private function waitingSalts(): array
    {
        return $this->guarded('outbox', function (): array {
            return array_column($this->services->outbox()->peek(), 'eventSalt');
        }, []);
    }

    /**
     * @return array{status: int, body: string, headers: array<string, string>}
     */
    public function cron(): array
    {
        return $this->routeGuarded('cron', function (): array {
            $request = new OcRequest($this->services->oc('request'));
            $answer = $this->services->cron()->respond($request->get('token'));
            if ($answer['status'] === 200) {
                $this->services->claimTrigger()->maybeSchedule(false);
            }

            return $answer + ['headers' => CronResponder::HEADERS];
        });
    }

    /**
     * @return array{status: int, body: string, headers: array<string, string>}
     */
    public function proof(): array
    {
        return $this->routeGuarded('domain proof', function (): array {
            $request = new OcRequest($this->services->oc('request'));
            $storeId = $this->services->storeId();
            $answer = $this->services->proof()->answer($request->get('nonce'), $this->services->storeHosts()->store($storeId), $request->host());

            return $answer + ['headers' => DomainProof::HEADERS];
        });
    }

    /**
     * A route that never shows a PHP error page: a failure answers a plain 500 and is recorded
     * shop-wide (the cron and the proof are called by machines, not by a store visitor).
     *
     * @param callable(): array{status: int, body: string, headers: array<string, string>} $work
     *
     * @return array{status: int, body: string, headers: array<string, string>}
     */
    private function routeGuarded(string $what, callable $work): array
    {
        try {
            return $work();
        } catch (\Throwable $e) {
            $message = sprintf('the %s route failed (%s: %s)', $what, get_class($e), ErrorText::message($e));
            try {
                $this->services->failures()->recordGlobal(self::FAILURE_CODE, $message);
            } catch (\Throwable $recordError) {
                $this->services->oc('log')->write('AxiTrace ERROR: ' . $message . '; recording it failed too (' . get_class($recordError) . ': ' . ErrorText::message($recordError) . ')');
            }

            return ['status' => 500, 'body' => "Internal error\n", 'headers' => ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store, private, max-age=0']];
        }
    }

    private function block(): string
    {
        $storeId = $this->services->storeId();
        if (!$this->services->config()->isEnabled($storeId)) {
            return '';
        }
        $request = new OcRequest($this->services->oc('request'));
        $route = $request->route();
        $product = null;
        if ($route === 'product/product' && is_numeric($request->get('product_id'))) {
            $product = $this->product((int) $request->get('product_id'));
        }
        $categoryId = null;
        $categoryName = '';
        $path = $request->get('path');
        if (is_string($path) && $path !== '') {
            $parts = explode('_', $path);
            $categoryId = (int) end($parts);
            $categoryName = $this->categoryName($categoryId);
        }
        $search = $request->get('search');
        $context = $this->services->pageContext()->build($route, $this->currency(), $product, $categoryId, $categoryName, is_string($search) ? $search : '');

        $base = $this->services->catalogUrl();
        $script = $this->services->isOpenCart4()
            ? $base . 'extension/axitrace/catalog/view/javascript/axitrace-storefront.js'
            : $base . 'catalog/view/javascript/axitrace/axitrace-storefront.js';

        return $this->services->header()->render(
            $storeId,
            $context,
            $base . 'index.php?route=extension/axitrace/status',
            $script . '?v=' . Version::EXTENSION,
            $this->nativeCookieGateClosed($request)
        );
    }

    /**
     * OpenCart 4 cookie policy (A7): closed while `config_cookie_id` is set and the shopper has not agreed.
     * Decided here from the request because OpenCart sets the `policy` cookie httpOnly: the storefront
     * script can never read it, so a gate the script had to open itself would stay closed forever.
     */
    private function nativeCookieGateClosed(OcRequest $request): bool
    {
        return NativeCookieGate::closed(
            $this->services->isOpenCart4(),
            (int) $this->services->oc('config')->get('config_cookie_id'),
            $request->cookies()
        );
    }

    /** The retry queue and the daily domain claim, after the response (PHP-FPM only on the storefront). */
    public function lazyWork(bool $storefront): void
    {
        $this->upgradeIfNeeded();
        $this->guarded('scheduled work', function () use ($storefront): void {
            $this->services->lazyTrigger()->maybeSchedule($storefront);
            $this->services->claimTrigger()->maybeSchedule($storefront);
        });
    }

    /**
     * The schema upgrade of a new extension version, also for a shop whose admin is never opened:
     * one state read per request; the upgrade after the response, throttled after a failure.
     */
    public function upgradeIfNeeded(): void
    {
        $this->guarded('schema upgrade', function (): void {
            $this->services->schemaUpgrade()->maybeUpgrade();
        });
    }

    private function enabled(): bool
    {
        return $this->services->config()->isEnabled($this->services->storeId());
    }

    private function currency(): string
    {
        $currency = $this->services->oc('session')->data['currency'] ?? $this->services->oc('config')->get('config_currency');

        return is_string($currency) ? strtoupper($currency) : '';
    }

    /** A price as the shopper sees it: with tax when the shop displays tax, in the session currency. */
    private function displayPrice(float $price, int $taxClassId): float
    {
        $config = $this->services->oc('config');
        $value = (float) $this->services->oc('tax')->calculate($price, $taxClassId, (bool) $config->get('config_tax'));

        return (float) $this->services->oc('currency')->convert($value, (string) $config->get('config_currency'), $this->currency());
    }

    private function product(int $productId): ?StorefrontProduct
    {
        $p = DB_PREFIX;
        $languageId = (int) $this->services->oc('config')->get('config_language_id');
        $rows = $this->services->db()->select(sprintf(
            'SELECT `p`.`product_id`, `p`.`model`, `p`.`price`, `p`.`tax_class_id`, `pd`.`name`, `m`.`name` AS `brand` FROM `%sproduct` `p`'
            . ' LEFT JOIN `%sproduct_description` `pd` ON (`pd`.`product_id` = `p`.`product_id` AND `pd`.`language_id` = %d)'
            . ' LEFT JOIN `%smanufacturer` `m` ON (`m`.`manufacturer_id` = `p`.`manufacturer_id`)'
            . ' WHERE `p`.`product_id` = %d LIMIT 1',
            $p,
            $p,
            $languageId,
            $p,
            $productId
        ));
        if (!isset($rows[0])) {
            return null;
        }
        $row = $rows[0];

        return new StorefrontProduct(
            $productId,
            html_entity_decode((string) $row['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            (string) $row['model'],
            $this->displayPrice((float) $row['price'], (int) $row['tax_class_id']),
            html_entity_decode((string) $row['brand'], ENT_QUOTES | ENT_HTML5, 'UTF-8')
        );
    }

    private function categoryName(int $categoryId): string
    {
        $rows = $this->services->db()->select(sprintf(
            'SELECT `name` FROM `%scategory_description` WHERE `category_id` = %d AND `language_id` = %d LIMIT 1',
            DB_PREFIX,
            $categoryId,
            (int) $this->services->oc('config')->get('config_language_id')
        ));

        return html_entity_decode((string) ($rows[0]['name'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * @return list<array{key: string, product: StorefrontProduct, quantity: int}>
     */
    private function cartProducts(): array
    {
        $items = [];
        foreach ((array) $this->services->oc('cart')->getProducts() as $line) {
            if (!is_array($line)) {
                continue;
            }
            $optionValueIds = [];
            foreach ((array) ($line['option'] ?? []) as $option) {
                if (is_array($option) && isset($option['option_value_id']) && is_numeric($option['option_value_id'])) {
                    $optionValueIds[] = (int) $option['option_value_id'];
                }
            }
            $items[] = [
                'key' => CartChanges::lineKey($line),
                'product' => new StorefrontProduct(
                    (int) ($line['product_id'] ?? 0),
                    html_entity_decode((string) ($line['name'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                    (string) ($line['model'] ?? ''),
                    $this->displayPrice((float) ($line['price'] ?? 0), (int) ($line['tax_class_id'] ?? 0)),
                    '',
                    '',
                    $optionValueIds
                ),
                'quantity' => max(1, (int) ($line['quantity'] ?? 1)),
            ];
        }

        return $items;
    }

    private function cart(): CartView
    {
        $items = $this->cartProducts();
        $value = 0.0;
        foreach ($items as $item) {
            $value += $item['product']->price() * $item['quantity'];
        }

        return new CartView($this->currency(), $value, $items);
    }

    /**
     * @template T
     *
     * @param callable(): T $work
     * @param T             $fallback
     *
     * @return T
     */
    private function guarded(string $what, callable $work, $fallback = null)
    {
        try {
            return $work();
        } catch (\Throwable $e) {
            $message = sprintf('the %s event failed (%s: %s)', $what, get_class($e), ErrorText::message($e));
            try {
                $this->services->failures()->record(self::FAILURE_CODE, $message, $this->services->storeId());
            } catch (\Throwable $recordError) {
                $this->services->oc('log')->write('AxiTrace ERROR: ' . $message . '; recording it failed too (' . get_class($recordError) . ': ' . ErrorText::message($recordError) . ')');
            }

            return $fallback;
        }
    }
}
