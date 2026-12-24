<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Storefront;

/**
 * The product search of one request, put together while OpenCart renders its search page: the typed
 * phrase, the number of products the shop's own search query counted, and the products of the page.
 * What the shop does not say stays unknown (null), never 0 and never the number of tiles.
 *
 * OpenCart keeps request values and product names HTML-escaped (`&quot;`); this class returns plain text.
 */
final class SearchResults
{
    public const MAX_ITEMS = 100;

    private string $term;

    private int $categoryId;

    private ?int $counted = null;

    /** @var array<string, array<string, mixed>> the product data of every rendered tile, by its HTML */
    private array $tiles = [];

    public function __construct(string $term, int $categoryId)
    {
        $this->term = $term;
        $this->categoryId = $categoryId;
    }

    /**
     * The phrase as typed, or '' when none was (an empty box, a tag listing, `search[]=`).
     *
     * @param mixed $value the `search` value of OpenCart's request
     */
    public static function typedTerm($value): string
    {
        return is_string($value) && trim($value) !== '' ? htmlspecialchars_decode($value, ENT_QUOTES) : '';
    }

    public function term(): string
    {
        return $this->term;
    }

    /**
     * An answer of `getTotalProducts`. The first one for this phrase and category is the page's own; the
     * menu and category modules count categories with the same method (without a phrase), and a module
     * may count the phrase again, after the page did.
     *
     * @param mixed $filter the method's argument (`filter_name` on OpenCart 3, `filter_search` on 4)
     * @param mixed $total  its result
     */
    public function counted($filter, $total): void
    {
        if ($this->counted !== null || !is_array($filter) || !is_numeric($total)) {
            return;
        }
        $phrase = self::typedTerm($filter['filter_search'] ?? $filter['filter_name'] ?? null);
        if ($phrase === '' || trim($phrase) !== trim($this->term) || (int) ($filter['filter_category_id'] ?? 0) !== $this->categoryId) {
            return;
        }
        $this->counted = (int) $total;
    }

    /**
     * A product tile OpenCart 4 rendered: its search page hands the theme the HTML of the tiles only.
     *
     * @param mixed $product the tile's data
     * @param mixed $html    the tile
     */
    public function tile($product, $html): void
    {
        if (is_array($product) && is_string($html) && $html !== '') {
            $this->tiles[$html] = $product;
        }
    }

    /**
     * Products found over all pages; null when the shop's query did not run (a search module of its
     * own) or counted fewer products than the page shows.
     *
     * @param mixed $products the `products` of the search page
     */
    public function total($products): ?int
    {
        return $this->counted !== null && $this->counted >= (is_array($products) ? count($products) : 0) ? $this->counted : null;
    }

    /**
     * The products of the page in display order. One entry without id or address makes the list
     * unreadable: leaving it out would move the place of every product after it.
     *
     * @param mixed $products the `products` of the search page: product data (OpenCart 3) or tile HTML (4)
     *
     * @return list<array{id: string, name: string, url: string}>
     */
    public function items($products): array
    {
        if (!is_array($products)) {
            throw new \UnexpectedValueException('The search page has no product list.');
        }

        $items = [];
        foreach (array_slice(array_values($products), 0, self::MAX_ITEMS) as $index => $product) {
            $data = is_string($product) ? ($this->tiles[$product] ?? null) : $product;
            $id = is_array($data) && is_numeric($data['product_id'] ?? null) ? (int) $data['product_id'] : 0;
            $url = is_array($data) && is_string($data['href'] ?? null) ? trim($data['href']) : '';
            if ($id <= 0 || $url === '') {
                throw new \UnexpectedValueException(sprintf('Entry %d of the search page has no product id or address.', $index + 1));
            }
            $items[] = [
                // The `productId` of the product view event: a click and the view that follows join on it.
                'id' => (string) $id,
                'name' => html_entity_decode(is_scalar($data['name'] ?? null) ? (string) $data['name'] : '', ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                'url' => htmlspecialchars_decode($url, ENT_QUOTES),
            ];
        }

        return $items;
    }
}
