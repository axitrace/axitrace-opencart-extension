<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Cost;

use Axitrace\OpenCart\Core\Adapter\TranslatorInterface;

/**
 * The "AxiTrace cost price" card of the admin product form, inserted just before the form's last
 * `</form>` (version-independent: no dependency on the OpenCart 3 or 4 form markup). Every value
 * and label is escaped; inputs are named for {@see CostInput}.
 */
final class CostFormRenderer
{
    public const CARD_ID = 'axitrace-cost-card';

    public const BOOTSTRAP_3 = 3;
    public const BOOTSTRAP_5 = 5;

    private TranslatorInterface $translator;

    public function __construct(TranslatorInterface $translator)
    {
        $this->translator = $translator;
    }

    /**
     * @param list<array{id: int, label: string}> $optionValues the product's option values
     * @param array<int, float>                   $costs        stored costs, option value id (0 = product) => cost
     */
    public function render(array $optionValues, array $costs, int $bootstrap): string
    {
        $t = $this->translator;
        $panel = $bootstrap === self::BOOTSTRAP_3 ? 'panel panel-default' : 'card mb-3';
        $heading = $bootstrap === self::BOOTSTRAP_3 ? 'panel-heading' : 'card-header';
        $body = $bootstrap === self::BOOTSTRAP_3 ? 'panel-body' : 'card-body';
        $group = $bootstrap === self::BOOTSTRAP_3 ? 'form-group' : 'mb-3';

        $html = sprintf('<div id="%s" class="%s">', self::CARD_ID, $panel)
            . sprintf('<div class="%s">%s</div>', $heading, self::e($t->trans('text_cost_card_title')))
            . sprintf('<div class="%s">', $body)
            . sprintf('<div class="%s"><label class="control-label form-label" for="axitrace-cost-product">%s</label>', $group, self::e($t->trans('entry_cost_price')))
            . sprintf(
                '<input type="text" inputmode="decimal" name="%s[product]" id="axitrace-cost-product" value="%s" class="form-control">',
                CostInput::FIELD,
                self::e(self::format($costs[ProductCostRepository::PRODUCT_LEVEL] ?? null))
            )
            . sprintf('<p class="help-block form-text">%s</p></div>', self::e($t->trans('help_cost_price')));

        if ($optionValues !== []) {
            $html .= sprintf('<p><strong>%s</strong></p><p class="help-block form-text">%s</p>', self::e($t->trans('entry_cost_adjustments')), self::e($t->trans('help_cost_adjustments')));
            foreach ($optionValues as $option) {
                $id = $option['id'];
                $html .= sprintf(
                    '<div class="%s"><label class="control-label form-label" for="axitrace-cost-option-%d">%s</label>'
                    . '<input type="text" inputmode="decimal" name="%s[option][%d]" id="axitrace-cost-option-%d" value="%s" class="form-control"></div>',
                    $group,
                    $id,
                    self::e($option['label']),
                    CostInput::FIELD,
                    $id,
                    $id,
                    self::e(self::format($costs[$id] ?? null))
                );
            }
        }

        return $html . '</div></div>';
    }

    /** Inserts the card before the last `</form>`; the HTML is returned unchanged when there is none or the card is there. */
    public static function inject(string $html, string $card): string
    {
        if ($card === '' || strpos($html, 'id="' . self::CARD_ID . '"') !== false) {
            return $html;
        }
        $position = strripos($html, '</form>');
        if ($position === false) {
            return $html;
        }

        return substr($html, 0, $position) . $card . substr($html, $position);
    }

    private static function format(?float $cost): string
    {
        if ($cost === null) {
            return '';
        }

        return rtrim(rtrim(number_format($cost, 4, '.', ''), '0'), '.');
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
