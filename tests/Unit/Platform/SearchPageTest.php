<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Unit\Platform;

use Axitrace\OpenCart\Core\Config\ExtensionConfig;
use Axitrace\OpenCart\Platform\EventMap;
use Axitrace\OpenCart\Platform\EventRegistrar;
use Axitrace\OpenCart\Platform\OcDb;
use Axitrace\OpenCart\Platform\Services;
use Axitrace\OpenCart\Platform\Storefront;
use PHPUnit\Framework\TestCase;

/**
 * The search page of both branches, event by event as OpenCart fires them, and the events of an
 * updated shop.
 *
 * @covers \Axitrace\OpenCart\Platform\Storefront
 * @covers \Axitrace\OpenCart\Platform\EventRegistrar
 */
final class SearchPageTest extends TestCase
{
    private const PAGE = '<html><body>results</body></html>';

    private FakeOpenCartDb $db;

    private FakeRegistry $registry;

    protected function setUp(): void
    {
        $this->db = new FakeOpenCartDb();
        $this->registry = new FakeRegistry($this->db);
        $this->setStatus('1');
    }

    public function testOpenCart3PrintsTheCountAndTheProductsOfThePage(): void
    {
        $storefront = $this->request(['route' => 'product/search', 'search' => 'lamp &amp; co'], false);
        $storefront->searchTotal([['filter_name' => 'lamp &amp; co', 'filter_tag' => 'lamp &amp; co', 'filter_category_id' => 0]], '37');

        $context = $this->context($storefront->searchPage(['products' => [['product_id' => '42', 'name' => 'Lamp', 'href' => 'http://shop.example.com/index.php?a=1&amp;product_id=42']]], self::PAGE));

        self::assertSame(['platform' => 'opencart', 'term' => 'lamp & co', 'total' => 37, 'items' => [['id' => '42', 'name' => 'Lamp', 'url' => 'http://shop.example.com/index.php?a=1&product_id=42']]], $context);
    }

    public function testOpenCart4ReadsTheProductsBehindTheTiles(): void
    {
        $storefront = $this->request(['route' => 'product/search', 'search' => 'lamp', 'category_id' => '20'], true);
        $storefront->searchTile([['product_id' => 42, 'name' => 'Lamp', 'href' => 'http://shop.example.com/lamp']], '<div>42</div>');
        $storefront->searchTotal([['filter_search' => 'lamp', 'filter_category_id' => 20]], 1);

        self::assertSame(
            ['platform' => 'opencart', 'term' => 'lamp', 'total' => 1, 'items' => [['id' => '42', 'name' => 'Lamp', 'url' => 'http://shop.example.com/lamp']]],
            $this->context($storefront->searchPage(['products' => ['<div>42</div>']], self::PAGE))
        );
    }

    public function testNoBlockWithoutATypedPhraseOrOutsideTheSearchPageOrWithTrackingOff(): void
    {
        $pages = [
            ['route' => 'product/search'],
            ['route' => 'product/search', 'search' => '  '],
            ['route' => 'product/search', 'tag' => 'lamp'],
            ['route' => 'product/category', 'search' => 'lamp', 'path' => '20'],
        ];
        foreach ($pages as $get) {
            self::assertSame(self::PAGE, $this->request($get, false)->searchPage(['products' => []], self::PAGE), (string) json_encode($get));
        }

        $this->setStatus('0');
        self::assertSame(self::PAGE, $this->request(['route' => 'product/search', 'search' => 'lamp'], false)->searchPage(['products' => []], self::PAGE));
    }

    public function testAnUnreadableListIsRecordedAndTheSearchStays(): void
    {
        $storefront = $this->request(['route' => 'product/search', 'search' => 'lamp'], true);
        $storefront->searchTotal([['filter_search' => 'lamp']], 29);

        $context = $this->context($storefront->searchPage(['products' => ['<div>banner</div>']], self::PAGE), false);

        self::assertSame(['platform' => 'opencart', 'term' => 'lamp', 'total' => 29], $context);
        self::assertStringContainsString('the search results event failed', implode("\n", $this->registry->log->lines));
    }

    /**
     * @dataProvider branches
     */
    public function testAnUpdatedShopGetsTheMissingEventsOnceAndKeepsTheOthers(bool $openCart4): void
    {
        $this->db->createEventTable($openCart4);
        $db = new OcDb($this->db, 'oc_');
        $db->execute(sprintf("INSERT INTO `oc_event` (`code`, %s`trigger`, `action`, `status`, `sort_order`) VALUES ('axitrace_header', %s'x', 'y', 0, 5)", $openCart4 ? '`description`, ' : '', $openCart4 ? "'', " : ''));
        $registrar = new EventRegistrar($db, $openCart4);

        $registrar->registerMissing();
        $registrar->registerMissing();

        $rows = $db->select('SELECT `code`, `trigger`, `action`, `status` FROM `oc_event`');
        self::assertEqualsCanonicalizing(EventMap::codes($openCart4), array_column($rows, 'code'));
        $byCode = array_column($rows, null, 'code');
        self::assertSame(['code' => 'axitrace_header', 'trigger' => 'x', 'action' => 'y', 'status' => '0'], $byCode['axitrace_header'], 'the merchant switched it off');
        self::assertSame(
            ['code' => 'axitrace_search', 'trigger' => 'catalog/view/*product/search/after', 'action' => 'extension/axitrace/event' . ($openCart4 ? '.' : '/') . 'searchPage', 'status' => '1'],
            $byCode['axitrace_search']
        );
    }

    /**
     * @return array<string, array{bool}>
     */
    public function branches(): array
    {
        return ['OpenCart 3' => [false], 'OpenCart 4' => [true]];
    }

    /** Every storefront handler of the map exists in the controller OpenCart calls. */
    public function testTheControllersHaveEveryHandler(): void
    {
        foreach ([['oc3/upload/catalog/controller/extension/axitrace/event.php', false], ['oc4/catalog/controller/event.php', true]] as [$file, $openCart4]) {
            $source = (string) file_get_contents(__DIR__ . '/../../../' . $file);
            foreach (EventMap::forBranch($openCart4) as $event) {
                if (strpos($event['trigger'], 'catalog/') === 0) {
                    self::assertStringContainsString('public function ' . $event['method'] . '(&$route', $source, $file);
                }
            }
        }
    }

    private function setStatus(string $status): void
    {
        (new Services($this->registry, true, sys_get_temp_dir(), ['http://shop.example.com/'], '4.1.0.4'))->settings()->replaceAll([
            ExtensionConfig::STATUS => $status,
            ExtensionConfig::PUBLIC_KEY => 'pk_live_' . str_repeat('ab', 16),
        ], 0);
    }

    /**
     * @param array<string, string> $get
     */
    private function request(array $get, bool $openCart4): Storefront
    {
        $this->registry->objects['request'] = (object) ['get' => $get, 'post' => [], 'server' => [], 'cookie' => []];

        return new Storefront(new Services($this->registry, $openCart4, sys_get_temp_dir(), ['http://shop.example.com/'], $openCart4 ? '4.1.0.4' : '3.0.3.8'));
    }

    /**
     * @return array<string, mixed>
     */
    private function context(string $page, bool $clean = true): array
    {
        if ($clean) {
            self::assertSame([], $this->registry->log->lines, 'no handler failed');
        }
        self::assertSame(1, preg_match('~<script type="application/json" id="axitrace-search-context">([^<]*)</script></body>~', $page, $m), $page);
        $json = json_decode($m[1] ?? '', true);
        self::assertIsArray($json);

        return $json;
    }
}
