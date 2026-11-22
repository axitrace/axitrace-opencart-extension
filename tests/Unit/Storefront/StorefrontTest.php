<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Unit\Storefront;

use Axitrace\OpenCart\Core\Config\EndpointResolver;
use Axitrace\OpenCart\Core\Config\ExtensionConfig;
use Axitrace\OpenCart\Core\Config\TrackingDomainPolicy;
use Axitrace\OpenCart\Core\Exclusion\CustomerGroupExclusion;
use Axitrace\OpenCart\Core\Storefront\CartView;
use Axitrace\OpenCart\Core\Storefront\HeaderRenderer;
use Axitrace\OpenCart\Core\Storefront\Outbox;
use Axitrace\OpenCart\Core\Storefront\OutboxEventFactory;
use Axitrace\OpenCart\Core\Storefront\PageContextBuilder;
use Axitrace\OpenCart\Core\Storefront\StatusResponder;
use Axitrace\OpenCart\Core\Storefront\StorefrontProduct;
use Axitrace\OpenCart\Tests\Support\ArraySession;
use Axitrace\OpenCart\Tests\Support\FakeEnvironment;
use Axitrace\OpenCart\Tests\Support\FakeHostResolver;
use Axitrace\OpenCart\Tests\Support\FixedRandom;
use Axitrace\OpenCart\Tests\Support\InMemoryConfigStore;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Axitrace\OpenCart\Core\Storefront\HeaderRenderer
 * @covers \Axitrace\OpenCart\Core\Storefront\PageContextBuilder
 * @covers \Axitrace\OpenCart\Core\Storefront\Outbox
 * @covers \Axitrace\OpenCart\Core\Storefront\OutboxEventFactory
 * @covers \Axitrace\OpenCart\Core\Storefront\StatusResponder
 * @covers \Axitrace\OpenCart\Core\Storefront\StorefrontJson
 * @covers \Axitrace\OpenCart\Core\Storefront\StorefrontProduct
 */
final class StorefrontTest extends TestCase
{
    private const PK = 'pk_live_0123456789abcdef0123456789abcdef';
    private const HOSTILE = '</script><img src=x onerror=1>';

    public function testConfigBlockKeysAndEscaping(): void
    {
        $block = $this->renderer(true)->render(0, $this->productContext(), 'https://shop.example.com/index.php?route=extension/axitrace/status', 'https://shop.example.com/catalog/view/javascript/axitrace/axitrace-storefront.js', true);

        self::assertSame(1, substr_count($block, '</script><script'), 'exactly the two elements, the product name cannot close the first');
        self::assertStringNotContainsString('<img', $block);
        self::assertStringContainsString('data-axitrace-opencart="1"', $block);
        self::assertStringNotContainsString('id="axitrace-config"', $block);

        preg_match('#<script type="application/json" id="axitrace-opencart-config">(.*?)</script>#', $block, $m);
        $config = json_decode($m[1] ?? '', true);
        self::assertIsArray($config);
        self::assertSame(['publicKey', 'sdkUrl', 'apiUrl', 'consentMode', 'consentCookie', 'nativeCookieGate', 'statusUrl', 'pageType', 'context', 'extensionVersion', 'debug'], array_keys($config));
        self::assertSame('https://stat.axitrace.com/axitrack.js', $config['sdkUrl']);
        self::assertTrue($config['nativeCookieGate']);
        self::assertSame('product', $config['pageType']);
        self::assertSame(self::HOSTILE, $config['context']['product']['name']);
    }

    public function testNothingWhenTrackingIsOff(): void
    {
        self::assertSame('', $this->renderer(false)->render(0, [], '', '', false));
    }

    public function testL1ThenL2ProducesExactlyOneBlockAndL2AloneOne(): void
    {
        $block = $this->renderer(true)->render(0, ['pageType' => 'home'], '/status', '/axitrace-storefront.js', false);
        $page = '<html><head><title>x</title></head><body></body></html>';

        $withL1 = str_replace('</head>', $block . '</head>', $page);
        self::assertSame(1, substr_count(HeaderRenderer::inject($withL1, $block), 'id="axitrace-opencart-config"'));
        self::assertSame(1, substr_count(HeaderRenderer::inject($page, $block), 'id="axitrace-opencart-config"'));
        self::assertSame('<html>no head</html>', HeaderRenderer::inject('<html>no head</html>', $block));
    }

    public function testPageTypesOfBothBranches(): void
    {
        self::assertSame('product', PageContextBuilder::pageType('product/product'));
        self::assertSame('home', PageContextBuilder::pageType(''));
        self::assertSame('cart', PageContextBuilder::pageType('checkout/cart'));
        self::assertSame('page', PageContextBuilder::pageType('account/login'));
        self::assertSame('page', PageContextBuilder::pageType('information/information'));
    }

    public function testPageContextHasNoCustomerData(): void
    {
        $context = $this->productContext();

        self::assertSame(['pageType', 'currency', 'product'], array_keys($context));
        self::assertSame(['id', 'productId', 'variantId', 'name', 'price', 'currency', 'quantity', 'sku'], array_keys($context['product']));
        $search = (new PageContextBuilder())->build('product/search', 'USD', null, null, '', ' chairs ');
        self::assertSame('chairs', $search['searchTerm']);
    }

    public function testOutboxCapAndDrainOnce(): void
    {
        $session = new ArraySession();
        $outbox = new Outbox($session, new FixedRandom());
        for ($i = 1; $i <= 25; ++$i) {
            $outbox->push('product.addToCart', ['n' => $i]);
        }

        $items = $outbox->drain();
        self::assertCount(Outbox::MAX_ITEMS, $items);
        self::assertSame(6, $items[0]['data']['n'], 'the oldest are dropped');
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $items[0]['eventSalt']);
        self::assertNotSame($items[0]['eventSalt'], $items[1]['eventSalt']);
        self::assertSame([], $outbox->drain());
    }

    public function testStatusResponderDrainsAndHidesTheOutboxOfAnExcludedCustomer(): void
    {
        $store = new InMemoryConfigStore([0 => [ExtensionConfig::STATUS => '1', ExtensionConfig::PUBLIC_KEY => self::PK, ExtensionConfig::EXCLUDED_CUSTOMER_GROUPS => '3']]);
        $config = new ExtensionConfig($store, false);
        $responder = new StatusResponder($config, new CustomerGroupExclusion($config));
        $outbox = new Outbox(new ArraySession(), new FixedRandom());

        $outbox->push('begin_checkout', ['value' => 1.0]);
        self::assertSame(['tracked' => false, 'events' => []], $responder->respond(0, 3, $outbox));
        self::assertSame([], $outbox->drain(), 'an excluded customer\'s events are discarded');

        $outbox->push('begin_checkout', ['value' => 1.0]);
        $guest = $responder->respond(0, null, $outbox);
        self::assertTrue($guest['tracked']);
        self::assertCount(1, $guest['events']);
        self::assertStringStartsWith('{"tracked":true,"events":[]', $responder->body(0, 1, $outbox));
    }

    public function testAnEventThatCannotBeEncodedStaysInTheOutbox(): void
    {
        $store = new InMemoryConfigStore([0 => [ExtensionConfig::STATUS => '1', ExtensionConfig::PUBLIC_KEY => self::PK]]);
        $config = new ExtensionConfig($store, false);
        $responder = new StatusResponder($config, new CustomerGroupExclusion($config));
        $outbox = new Outbox(new ArraySession(), new FixedRandom());
        $outbox->push('begin_checkout', ['value' => NAN]);

        try {
            $responder->body(0, null, $outbox);
            self::fail('the body cannot be encoded');
        } catch (\JsonException $e) {
            self::assertCount(1, $outbox->peek(), 'not drained: the event is not lost');
        }
        self::assertStringNotContainsString('tracked', StatusResponder::FALLBACK_BODY);
    }

    public function testOutboxEventShapes(): void
    {
        $factory = new OutboxEventFactory();
        $product = new StorefrontProduct(42, 'Chair', 'M-42', 19.99, '', '', [40, 31]);

        $add = $factory->addToCart($product, 2, 'usd');
        self::assertSame('31-40', $add['variantId']);
        self::assertSame(39.98, $add['value']);
        self::assertSame('opencart', $add['source']);
        self::assertSame('USD', $add['currency']);

        $cart = new CartView('EUR', 50.0, [['product' => $product, 'quantity' => 2]]);
        self::assertSame(2, $factory->beginCheckout($cart)['itemCount']);
        $paymentInfo = $factory->paymentInfo($cart, 'cod.cod');
        self::assertSame('cod', $paymentInfo['payment_type']);
        self::assertArrayNotHasKey('paymentType', $paymentInfo);
        self::assertArrayNotHasKey('payment_type', $factory->paymentInfo($cart, '<bad>'));
    }

    /**
     * @return array<string, mixed>
     */
    private function productContext(): array
    {
        return (new PageContextBuilder())->build('product/product', 'USD', new StorefrontProduct(42, self::HOSTILE, 'M-42', 19.99));
    }

    private function renderer(bool $enabled): HeaderRenderer
    {
        $config = new ExtensionConfig(new InMemoryConfigStore([0 => [ExtensionConfig::STATUS => $enabled ? '1' : '0', ExtensionConfig::PUBLIC_KEY => self::PK]]), true);

        return new HeaderRenderer($config, new EndpointResolver(new FakeEnvironment(), new TrackingDomainPolicy(new FakeHostResolver())));
    }
}
