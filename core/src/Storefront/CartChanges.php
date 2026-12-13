<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Storefront;

/**
 * Theme-agnostic add to cart: compares the cart with the snapshot kept in the session at the
 * previous storefront request. A line whose quantity grew is an addition of the difference,
 * whichever controller changed the cart (OpenCart's `checkout/cart.add`, a theme's own route such
 * as `extension/so_theme/soconfig/cart.add`, a quick-checkout module).
 *
 * No snapshot yet, or a different cart owner (the shopper logged in or out, and OpenCart merged or
 * swapped the saved cart), only records the current cart: lines the shopper did not add on this
 * visit are never reported as added.
 */
final class CartChanges
{
    public const SESSION_KEY = 'axitrace_cart';

    /** @var array{owner: string, lines: array<string, int>} */
    private array $snapshot;

    /** @var array<string, int> */
    private array $additions;

    /**
     * @param array{owner: string, lines: array<string, int>} $snapshot
     * @param array<string, int>                             $additions
     */
    private function __construct(array $snapshot, array $additions)
    {
        $this->snapshot = $snapshot;
        $this->additions = $additions;
    }

    /**
     * @param mixed              $previous what the session held under {@see SESSION_KEY}
     * @param string             $owner    who the cart belongs to (`guest`, `customer:<id>`)
     * @param array<string, int> $current  quantity per cart line key
     */
    public static function compare($previous, string $owner, array $current): self
    {
        $lines = [];
        foreach ($current as $key => $quantity) {
            if ((int) $quantity > 0) {
                $lines[(string) $key] = (int) $quantity;
            }
        }
        $snapshot = ['owner' => $owner, 'lines' => $lines];
        $before = self::previousLines($previous, $owner);
        if ($before === null) {
            return new self($snapshot, []);
        }
        $additions = [];
        foreach ($lines as $key => $quantity) {
            $delta = $quantity - ($before[$key] ?? 0);
            if ($delta > 0) {
                $additions[$key] = $delta;
            }
        }

        return new self($snapshot, $additions);
    }

    /**
     * What to store under {@see SESSION_KEY}.
     *
     * @return array{owner: string, lines: array<string, int>}
     */
    public function snapshot(): array
    {
        return $this->snapshot;
    }

    /**
     * Added quantity per cart line key, in cart order.
     *
     * @return array<string, int>
     */
    public function additions(): array
    {
        return $this->additions;
    }

    /**
     * The line key of an OpenCart cart line: its `cart_id` (one row per product and option set in
     * OpenCart 3 and 4), else the product with its options.
     *
     * @param array<mixed> $line a row of `cart->getProducts()`
     */
    public static function lineKey(array $line): string
    {
        if (isset($line['cart_id']) && is_scalar($line['cart_id']) && (string) $line['cart_id'] !== '') {
            return 'c' . (string) $line['cart_id'];
        }
        $options = [];
        foreach ((array) ($line['option'] ?? []) as $option) {
            if (is_array($option)) {
                $options[] = (string) ($option['product_option_id'] ?? '') . '=' . (string) ($option['product_option_value_id'] ?? ($option['value'] ?? ''));
            }
        }
        sort($options);

        return 'p' . (int) ($line['product_id'] ?? 0) . ($options === [] ? '' : ':' . md5(implode('&', $options)));
    }

    /**
     * @param mixed $previous
     *
     * @return array<string, int>|null null when there is nothing to compare with
     */
    private static function previousLines($previous, string $owner): ?array
    {
        if (!is_array($previous) || !isset($previous['owner'], $previous['lines']) || $previous['owner'] !== $owner || !is_array($previous['lines'])) {
            return null;
        }
        $lines = [];
        foreach ($previous['lines'] as $key => $quantity) {
            if (is_numeric($quantity)) {
                $lines[(string) $key] = (int) $quantity;
            }
        }

        return $lines;
    }
}
