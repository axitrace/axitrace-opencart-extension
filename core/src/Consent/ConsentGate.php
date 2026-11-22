<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Consent;

/**
 * Every consent rule of the extension, as pure functions (port of the Shopware plugin's and the
 * PrestaShop module's ConsentGate). The browser gate lives in assets/axitrace-storefront.js; this
 * class is the canonical definition of "this cookie value means consent". DENY_VALUES is
 * byte-identical to the web SDK's CONSENT_DENY_VALUES (tests/fixtures/sdk_deny_values.txt, A46).
 */
final class ConsentGate
{
    public const DECISION_GRANTED = 'granted';
    public const DECISION_DENIED = 'denied';

    /** Cookie values that are present but do NOT mean consent. */
    public const DENY_VALUES = ['', '0', 'false', 'no', 'deny', 'denied', 'opt-out'];

    /** A present cookie whose value is not in the deny-list is a grant; absence is no grant. */
    public function isGrantSignal(?string $raw): bool
    {
        if ($raw === null) {
            return false;
        }

        return !in_array(strtolower(trim($raw)), self::DENY_VALUES, true);
    }

    /**
     * The decision provable from the consent cookie of one request: granted, denied, or null when
     * there is no cookie (or no cookie name configured).
     */
    public function decisionFromCookie(string $cookieName, ?string $raw): ?string
    {
        if ($cookieName === '' || $raw === null) {
            return null;
        }

        return $this->isGrantSignal($raw) ? self::DECISION_GRANTED : self::DECISION_DENIED;
    }

    /**
     * May an order be sent server-side in this mode, given the decision recorded for it? A missing
     * decision is never treated as granted in mode "all" (fail-closed).
     */
    public function allowsServerTracking(string $mode, ?string $storedDecision): bool
    {
        if (!ConsentMode::requiresServerConsent($mode)) {
            return true;
        }

        return $storedDecision === self::DECISION_GRANTED;
    }
}
