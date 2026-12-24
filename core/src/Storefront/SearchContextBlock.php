<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Storefront;

/**
 * The JSON element `axitrace-search-context` of a search results page. The AxiTrace SDK (0.38 or newer)
 * reads it and sends the search and the clicks on its results; the element is the same in every AxiTrace
 * shop plugin. It holds nothing about the visitor, so a page cache may serve it to anyone.
 */
final class SearchContextBlock
{
    public const ELEMENT_ID = 'axitrace-search-context';
    public const PLATFORM = 'opencart';

    private function __construct()
    {
    }

    /**
     * @param int|null                                                $total null = unknown, left out
     * @param list<array{id: string, name: string, url: string}>|null $items null = unreadable, left out
     */
    public static function render(string $term, ?int $total, ?array $items): string
    {
        $context = ['platform' => self::PLATFORM, 'term' => $term];
        if ($total !== null) {
            $context['total'] = $total;
        }
        if ($items !== null) {
            $context['items'] = $items;
        }

        return sprintf('<script type="application/json" id="%s">%s</script>', self::ELEMENT_ID, StorefrontJson::encode($context));
    }

    /** The page with the block before its last `</body>` (at the end without one); unchanged when it has the block. */
    public static function inject(string $html, string $block): string
    {
        if (strpos($html, 'id="' . self::ELEMENT_ID . '"') !== false) {
            return $html;
        }
        $position = strripos($html, '</body>');

        return $position === false ? $html . $block : substr($html, 0, $position) . $block . substr($html, $position);
    }
}
