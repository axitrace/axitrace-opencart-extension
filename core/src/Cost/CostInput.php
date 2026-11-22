<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Cost;

/**
 * The posted "AxiTrace cost price" card of the product form (`axitrace_cost[product]`,
 * `axitrace_cost[option][<option_value_id>]`), validated: the product-level cost is a decimal of
 * at least 0 (empty = no cost), an adjustment a signed decimal (empty = none). Decimal commas are
 * accepted.
 */
final class CostInput
{
    public const FIELD = 'axitrace_cost';
    public const ERROR_PRODUCT_COST = 'error_cost_price';
    public const ERROR_ADJUSTMENT = 'error_cost_adjustment';

    private ?float $productCost;

    /** @var array<int, float> */
    private array $adjustments;

    /** @var list<string> */
    private array $errors;

    private bool $present;

    /**
     * @param array<int, float> $adjustments
     * @param list<string>      $errors
     */
    private function __construct(bool $present, ?float $productCost, array $adjustments, array $errors)
    {
        $this->present = $present;
        $this->productCost = $productCost;
        $this->adjustments = $adjustments;
        $this->errors = $errors;
    }

    /**
     * @param array<string, mixed> $post the posted form ($this->request->post)
     */
    public static function fromPost(array $post): self
    {
        $card = $post[self::FIELD] ?? null;
        if (!is_array($card)) {
            // The card was not on the form (another admin tool saved the product): keep the costs.
            return new self(false, null, [], []);
        }

        $errors = [];
        $productCost = null;
        $raw = self::text($card['product'] ?? null);
        if ($raw !== '') {
            $value = self::decimal($raw);
            if ($value === null || $value < 0.0) {
                $errors[] = self::ERROR_PRODUCT_COST;
            } else {
                $productCost = $value;
            }
        }

        $adjustments = [];
        $options = $card['option'] ?? [];
        if (is_array($options)) {
            foreach ($options as $optionValueId => $rawAdjustment) {
                $text = self::text($rawAdjustment);
                if ($text === '') {
                    continue;
                }
                $value = self::decimal($text);
                if ($value === null || !ctype_digit((string) $optionValueId) || (int) $optionValueId < 1) {
                    if (!in_array(self::ERROR_ADJUSTMENT, $errors, true)) {
                        $errors[] = self::ERROR_ADJUSTMENT;
                    }
                    continue;
                }
                $adjustments[(int) $optionValueId] = $value;
            }
        }

        return new self(true, $productCost, $adjustments, $errors);
    }

    /** False when the request carried no cost card: the stored costs must stay as they are. */
    public function isPresent(): bool
    {
        return $this->present;
    }

    public function productCost(): ?float
    {
        return $this->productCost;
    }

    /** @return array<int, float> */
    public function adjustments(): array
    {
        return $this->adjustments;
    }

    /** @return list<string> language keys */
    public function errors(): array
    {
        return $this->errors;
    }

    public function isValid(): bool
    {
        return $this->errors === [];
    }

    /**
     * @param mixed $value
     */
    private static function text($value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }

    private static function decimal(string $raw): ?float
    {
        if (strpos($raw, '.') === false) {
            $raw = str_replace(',', '.', $raw);
        }
        if (preg_match('/^[+-]?\d{1,11}(\.\d{1,4})?$/', $raw) !== 1) {
            return null;
        }

        return (float) $raw;
    }
}
