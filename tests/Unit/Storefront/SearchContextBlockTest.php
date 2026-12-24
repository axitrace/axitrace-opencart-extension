<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Unit\Storefront;

use Axitrace\OpenCart\Core\Storefront\SearchContextBlock;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Axitrace\OpenCart\Core\Storefront\SearchContextBlock
 */
final class SearchContextBlockTest extends TestCase
{
    public function testTheContractWithTheSdk(): void
    {
        $items = [['id' => '12', 'name' => 'Sofa', 'url' => 'https://shop.example/sofa']];

        self::assertSame(
            ['platform' => 'opencart', 'term' => 'red sofa', 'total' => 37, 'items' => $items],
            self::json(SearchContextBlock::render('red sofa', 37, $items))
        );
    }

    public function testNothingFoundIsZeroAndUnknownIsLeftOut(): void
    {
        self::assertSame(['platform' => 'opencart', 'term' => 'zzz', 'total' => 0, 'items' => []], self::json(SearchContextBlock::render('zzz', 0, [])));
        self::assertSame(['platform' => 'opencart', 'term' => 'zzz'], self::json(SearchContextBlock::render('zzz', null, null)));
    }

    public function testAHostilePhraseCannotCloseTheElement(): void
    {
        $term = "</script><script>alert('1')</script> \"mug\" & co";
        $block = SearchContextBlock::render($term, 0, []);

        self::assertSame(1, substr_count($block, '<script'));
        self::assertSame(1, substr_count($block, '</script'));
        self::assertSame($term, self::json($block)['term']);
    }

    public function testTheBlockStandsOnceBeforeTheEndOfTheBody(): void
    {
        $page = SearchContextBlock::inject('<html><body>x</body></html>', SearchContextBlock::render('a', 1, []));

        self::assertStringStartsWith('<html><body>x<script type="application/json" id="axitrace-search-context">', $page);
        self::assertStringEndsWith('</script></body></html>', $page);
        self::assertSame($page, SearchContextBlock::inject($page, SearchContextBlock::render('b', 2, [])), 'an event registered twice prints one block');
        self::assertStringStartsWith('part<script', SearchContextBlock::inject('part', SearchContextBlock::render('a', 1, [])));
    }

    /**
     * @return array<string, mixed>
     */
    private static function json(string $block): array
    {
        self::assertSame(1, preg_match('~^<script type="application/json" id="axitrace-search-context">([^<]*)</script>$~', $block, $m));
        $json = json_decode($m[1] ?? '', true);
        self::assertIsArray($json);

        return $json;
    }
}
