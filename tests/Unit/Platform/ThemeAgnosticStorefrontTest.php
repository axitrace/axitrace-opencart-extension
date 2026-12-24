<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Unit\Platform;

use Axitrace\OpenCart\Core\Config\ExtensionConfig;
use Axitrace\OpenCart\Core\Storefront\CartChanges;
use Axitrace\OpenCart\Platform\OcSession;
use Axitrace\OpenCart\Platform\Services;
use Axitrace\OpenCart\Platform\Storefront;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/SentHeaders.php';

/**
 * Add to cart and begin_checkout on a store whose theme or checkout module bypasses OpenCart's own
 * `checkout/cart.add` and `checkout/checkout` controllers (production: SmartAddons so_theme adds
 * through `extension/so_theme/soconfig/cart.add`, ajax_quick_checkout takes over the checkout page).
 *
 * @covers \Axitrace\OpenCart\Platform\Storefront
 */
final class ThemeAgnosticStorefrontTest extends TestCase
{
    private FakeRegistry $registry;

    private FakeSession $session;

    /** What another request of the same shopper does while ours is reading the cart. */
    private ?\Closure $meanwhile = null;

    /** @var list<array<string, mixed>> */
    private array $cartLines = [];

    protected function setUp(): void
    {
        $db = new FakeOpenCartDb();
        $this->registry = new FakeRegistry($db);
        (new Services($this->registry, true, sys_get_temp_dir(), ['http://shop.example.com/'], '4.1.0.4'))->settings()->replaceAll([
            ExtensionConfig::STATUS => '1',
            ExtensionConfig::PUBLIC_KEY => 'pk_live_' . str_repeat('ab', 16),
        ], 0);
        $test = $this;
        $this->registry->objects['cart'] = new class ($test) {
            private ThemeAgnosticStorefrontTest $test;

            public function __construct(ThemeAgnosticStorefrontTest $test)
            {
                $this->test = $test;
            }

            /** @return list<array<string, mixed>> */
            public function getProducts(): array
            {
                return $this->test->lines();
            }

            public function hasProducts(): bool
            {
                return $this->test->lines() !== [];
            }
        };
        $this->registry->objects['customer'] = new class () {
            public function isLogged(): bool
            {
                return false;
            }

            public function getId(): int
            {
                return 0;
            }
        };
        $this->registry->objects['tax'] = new class () {
            public function calculate(float $value, int $taxClassId, bool $show): float
            {
                return $value;
            }
        };
        $this->registry->objects['currency'] = new class () {
            public function convert(float $value, string $from, string $to): float
            {
                return $value;
            }
        };
        $this->registry->objects['session'] = $this->session = new FakeSession(['currency' => 'INR']);
    }

    /** @return list<array<string, mixed>> */
    public function lines(): array
    {
        if ($this->meanwhile !== null) {
            ($this->meanwhile)($this->session);
        }

        return $this->cartLines;
    }

    public function testAThemeAddToCartRouteReachesTheStatusAnswer(): void
    {
        $this->request()->status(); // the page's first status poll records the empty cart
        $this->cartLines = [$this->line(7, 40, 2)]; // POST extension/so_theme/soconfig/cart.add

        $events = $this->events($this->request()->status()); // the re-poll after that request

        self::assertCount(1, $events);
        self::assertSame('product.addToCart', $events[0]['event']);
        self::assertSame(2, $events[0]['data']['quantity'] ?? null);
        self::assertSame(200.0, $events[0]['data']['value']);
        self::assertSame([], $this->events($this->request()->status()), 'reported once');
    }

    public function testOpenCartsOwnAddToCartIsReportedOnceNotTwice(): void
    {
        $this->request()->status();
        $this->cartLines = [$this->line(7, 40, 1)];
        $request = $this->request('checkout/cart.add', ['product_id' => '40', 'quantity' => '1']);
        $this->registry->objects['response'] = new class () {
            public function getOutput(): string
            {
                return '{"success":"added"}';
            }
        };
        $request->cartAdd();

        $events = $this->events($this->request()->status());

        self::assertSame(['product.addToCart'], array_column($events, 'event'));
    }

    public function testACheckoutModulePageSendsBeginCheckoutFromTheHeader(): void
    {
        $this->cartLines = [$this->line(7, 40, 1)];

        $this->request('checkout/checkout')->analyticsBlock(); // the module answered instead of the core controller
        $events = $this->events($this->request()->status());

        self::assertSame(['begin_checkout'], array_column($events, 'event'));
        self::assertSame(100.0, $events[0]['data']['value']);
    }

    public function testTheCoreCheckoutEventAndItsHeaderSendOneBeginCheckout(): void
    {
        $this->cartLines = [$this->line(7, 40, 1)];

        $storefront = $this->request('checkout/checkout');
        $storefront->checkoutBegin();
        $storefront->analyticsBlock();

        self::assertSame(['begin_checkout'], array_column($this->events($this->request()->status()), 'event'));
    }

    public function testAnEmptyCartOrAnotherPageSendsNoBeginCheckout(): void
    {
        $this->request('checkout/checkout')->analyticsBlock();
        $this->cartLines = [$this->line(7, 40, 1)];
        $this->request('checkout/cart')->analyticsBlock();
        $this->request('checkout/success')->analyticsBlock();

        self::assertNotContains('begin_checkout', array_column($this->events($this->request()->status()), 'event'));
    }

    public function testAStatusPollNextToACheckoutStepDoesNotUndoIt(): void
    {
        $status = $this->request();
        $this->meanwhile = static function (FakeSession $session): void {
            $session->stored['payment_method'] = ['code' => 'cod.cod'];
            $session->stored['customer_id'] = 12;
        };

        $status->status();
        $this->session->close(); // OpenCart writes the whole session when our request ends

        self::assertSame(['code' => 'cod.cod'], $this->session->stored['payment_method'] ?? null);
        self::assertSame(12, $this->session->stored['customer_id'] ?? null);
        self::assertSame('INR', $this->session->stored['currency']);
        self::assertSame(['owner' => 'guest', 'lines' => []], $this->session->stored[CartChanges::SESSION_KEY] ?? null, 'our own entry is stored');
    }

    public function testAnEventAddedDuringTheStatusPollWaitsForTheNextOneAndASentOneIsGone(): void
    {
        $this->cartLines = [$this->line(7, 40, 1)];
        $this->request('checkout/checkout')->analyticsBlock();
        $status = $this->request();
        $added = ['event' => 'add_payment_info', 'eventSalt' => 'added-meanwhile', 'data' => ['payment_type' => 'cod']];
        $newer = ['owner' => 'guest', 'lines' => ['c7' => 5]];
        $this->meanwhile = static function (FakeSession $session) use ($added, $newer): void {
            $session->stored[OcSession::KEY][] = $added;
            $session->stored[CartChanges::SESSION_KEY] = $newer;
        };

        self::assertSame(['begin_checkout'], array_column($this->events($status->status()), 'event'));
        $this->meanwhile = null;
        $this->session->close();

        self::assertSame([$added], $this->session->stored[OcSession::KEY]);
        self::assertSame($newer, $this->session->stored[CartChanges::SESSION_KEY], 'the newer snapshot of the other request stays');
    }

    public function testASessionThatIsNotStoredYetKeepsWhatThisRequestWrote(): void
    {
        $status = $this->request();
        $this->session->stored = [];

        $status->status();

        self::assertSame('INR', $this->session->data['currency']);
        self::assertArrayHasKey(CartChanges::SESSION_KEY, $this->session->data);
    }

    public function testTheStatusAnswerSendsNoCookie(): void
    {
        SentHeaders::$removed = [];

        $this->request()->status();

        self::assertSame(['Set-Cookie'], SentHeaders::$removed);
    }

    /**
     * A new request: OpenCart builds a new registry graph, so the request-scoped flags start empty.
     *
     * @param array<string, string> $post
     */
    private function request(string $route = 'extension/axitrace/status', array $post = []): Storefront
    {
        $this->session->close(); // the request before this one ended
        $this->session->start($this->session->getId());
        $this->registry->objects['request'] = (object) ['get' => ['route' => $route], 'post' => $post, 'server' => ['REMOTE_ADDR' => '203.0.113.7', 'HTTP_HOST' => 'shop.example.com'], 'cookie' => []];

        return new Storefront(new Services($this->registry, true, sys_get_temp_dir(), ['http://shop.example.com/'], '4.1.0.4'));
    }

    /**
     * @return array<string, mixed>
     */
    private function line(int $cartId, int $productId, int $quantity): array
    {
        return ['cart_id' => $cartId, 'product_id' => $productId, 'name' => 'Drill', 'model' => 'DA970', 'price' => 100.0, 'tax_class_id' => 0, 'quantity' => $quantity, 'option' => []];
    }

    /**
     * @return list<array{event: string, data: array<string, mixed>}>
     */
    private function events(string $body): array
    {
        $json = json_decode($body, true);
        self::assertIsArray($json, $body);
        self::assertTrue($json['tracked'] ?? null, $body);
        self::assertSame([], $this->registry->log->lines, 'no handler failed');

        return $json['events'];
    }
}
