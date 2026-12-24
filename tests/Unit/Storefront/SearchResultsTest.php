<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Unit\Storefront;

use Axitrace\OpenCart\Core\Storefront\SearchResults;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Axitrace\OpenCart\Core\Storefront\SearchResults
 */
final class SearchResultsTest extends TestCase
{
    public function testTheTypedPhraseIsPlainText(): void
    {
        self::assertSame('5" <b>steel</b> & co', SearchResults::typedTerm('5&quot; &lt;b&gt;steel&lt;/b&gt; &amp; co'));
        self::assertSame('&quot;', SearchResults::typedTerm('&amp;quot;'), 'decoded once: the visitor typed an entity');
        self::assertSame(' lamp ', SearchResults::typedTerm(' lamp '));
    }

    public function testNoPhraseIsNoSearch(): void
    {
        foreach ([null, '', '   ', ['lamp']] as $value) {
            self::assertSame('', SearchResults::typedTerm($value));
        }
    }

    public function testTheTotalIsTheShopsCountOfThisSearch(): void
    {
        foreach (['filter_name', 'filter_search'] as $key) {
            $search = new SearchResults('5" lamp', 0);
            $search->counted(['filter_category_id' => 20], 12);
            $search->counted([$key => 'other'], 5);
            $search->counted([$key => '5&quot; lamp', 'filter_category_id' => 20], 6);
            self::assertNull($search->total([]), 'another count is not the total of this search');

            $search->counted([$key => '5&quot; lamp', 'filter_category_id' => 0], '37');
            $search->counted([$key => '5&quot; lamp'], 3);
            self::assertSame(37, $search->total(array_fill(0, 12, [])), 'the first count of the search, not the tiles');
        }
    }

    public function testACategoryFilterCountsItsOwnTotal(): void
    {
        $search = new SearchResults('lamp', 20);
        $search->counted(['filter_search' => 'lamp', 'filter_category_id' => 0], 37);
        $search->counted(['filter_search' => 'lamp', 'filter_category_id' => '20'], 4);

        self::assertSame(4, $search->total([]));
    }

    public function testNothingFoundIsZeroAndACountBelowTheTilesIsUnknown(): void
    {
        $search = new SearchResults('lamp', 0);
        $search->counted(['filter_search' => 'lamp'], 0);

        self::assertSame(0, $search->total([]));
        self::assertNull($search->total([['product_id' => 1]]));
    }

    public function testItemsOfOpenCart3(): void
    {
        self::assertSame(
            [
                ['id' => '42', 'name' => 'Bolt 5" & co', 'url' => 'http://shop.example.com/index.php?route=product/product&product_id=42&search=bolt'],
                ['id' => '7', 'name' => 'Nut', 'url' => 'http://shop.example.com/nut'],
            ],
            (new SearchResults('bolt', 0))->items([
                ['product_id' => '42', 'name' => 'Bolt 5&quot; &amp; co', 'href' => 'http://shop.example.com/index.php?route=product/product&amp;product_id=42&amp;search=bolt'],
                ['product_id' => 7, 'name' => 'Nut', 'href' => 'http://shop.example.com/nut'],
            ])
        );
    }

    public function testItemsOfOpenCart4FollowThePageNotTheOrderOfRendering(): void
    {
        $search = new SearchResults('lamp', 0);
        foreach ([1, 2, 3] as $id) {
            $search->tile(['product_id' => $id, 'name' => 'Lamp ' . $id, 'href' => 'http://shop.example.com/lamp-' . $id], '<div>' . $id . '</div>');
        }

        self::assertSame(['3', '1'], array_column($search->items(['<div>3</div>', '<div>1</div>']), 'id'));
    }

    public function testAtMostAHundredItems(): void
    {
        $items = (new SearchResults('x', 0))->items(array_fill(0, 130, ['product_id' => 1, 'name' => 'x', 'href' => 'http://shop.example.com/x']));

        self::assertCount(SearchResults::MAX_ITEMS, $items);
    }

    /**
     * @dataProvider unreadableLists
     *
     * @param mixed $products
     */
    public function testAnUnreadableEntryMakesTheListUnknown($products): void
    {
        $this->expectException(\UnexpectedValueException::class);
        (new SearchResults('x', 0))->items($products);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public function unreadableLists(): array
    {
        $good = ['product_id' => 1, 'name' => 'x', 'href' => 'http://shop.example.com/x'];

        return [
            'no list' => [null],
            'a tile nobody rendered' => [['<div>banner</div>']],
            'no id' => [[$good, ['name' => 'banner', 'href' => '/x']]],
            'no address' => [[$good, ['product_id' => 2]]],
        ];
    }
}
