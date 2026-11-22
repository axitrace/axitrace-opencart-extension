<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Consent;

/**
 * When the browser SDK may load and whether server-side order events wait for consent. Values
 * and semantics are identical to the AxiTrace Shopware and PrestaShop integrations.
 */
final class ConsentMode
{
    /** Load immediately, send everything (default). */
    public const OFF = 'off';

    /** Hold the browser SDK until a consent signal; server-side order events are always sent. */
    public const BROWSER = 'browser';

    /** Hold the browser SDK and send server-side order events only when the shopper consented. */
    public const ALL = 'all';

    public const ALL_MODES = [self::OFF, self::BROWSER, self::ALL];

    private function __construct()
    {
    }

    /** Unset or unknown values fall back to {@see OFF}: an update never starts gating by itself. */
    public static function fromConfigValue(?string $raw): string
    {
        $mode = strtolower(trim((string) $raw));

        return in_array($mode, self::ALL_MODES, true) ? $mode : self::OFF;
    }

    public static function isValid(string $mode): bool
    {
        return in_array($mode, self::ALL_MODES, true);
    }

    public static function requiresServerConsent(string $mode): bool
    {
        return $mode === self::ALL;
    }
}
