<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Normalizer;

/**
 * Which order amount is reported as the purchase value. Values are identical to the AxiTrace
 * Shopware and PrestaShop integrations, so the panel and the docs describe one setting.
 */
final class ConversionValueBasis
{
    /** Order total as paid by the buyer, including VAT and shipping (default). */
    public const GROSS_TOTAL = 'gross_total';

    /** Order total including VAT, without shipping. */
    public const GROSS_EXCL_SHIPPING = 'gross_excl_shipping';

    /** Order total excluding VAT, including net shipping. */
    public const NET_TOTAL = 'net_total';

    /** Product revenue only, excluding VAT and shipping. */
    public const NET_EXCL_SHIPPING = 'net_excl_shipping';

    public const ALL_BASES = [self::GROSS_TOTAL, self::GROSS_EXCL_SHIPPING, self::NET_TOTAL, self::NET_EXCL_SHIPPING];

    private function __construct()
    {
    }

    public static function fromConfigValue(?string $raw): string
    {
        $basis = strtolower(trim((string) $raw));

        return in_array($basis, self::ALL_BASES, true) ? $basis : self::GROSS_TOTAL;
    }

    public static function isValid(string $basis): bool
    {
        return in_array($basis, self::ALL_BASES, true);
    }

    public static function includesTax(string $basis): bool
    {
        return $basis === self::GROSS_TOTAL || $basis === self::GROSS_EXCL_SHIPPING;
    }

    public static function includesShipping(string $basis): bool
    {
        return $basis === self::GROSS_TOTAL || $basis === self::NET_TOTAL;
    }
}
