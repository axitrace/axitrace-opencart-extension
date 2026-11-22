<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Purchase;

/**
 * The purchase and refund state machine of one order, as a pure function (plan, Architecture
 * Decision, D8). On each order history event with new status S:
 *
 *   1. (checked by the caller: disabled, no public key, excluded group, mode "all" without
 *      consent -> void)
 *   2. S in the refund statuses: sent -> refund; not sent -> void. Refund statuses take precedence.
 *   3. S in the cancel statuses: sent -> cancel; not sent -> void.
 *   4. S in the purchase statuses and not sent -> send (trigger "status"). The purchase statuses
 *      are the merchant's list, or OpenCart's processing + complete statuses read live, minus the
 *      refund and cancel lists.
 *   5. The payment code is in the COD list, S > 0, not sent -> send (trigger "cod").
 *   6. Otherwise nothing.
 *
 * "Sent" means claimed: a purchase queued for a retry has left the decision path. A void order
 * that later reaches a purchase status is still sent (a revived and paid order is a sale).
 */
final class PurchaseEligibility
{
    /**
     * @param list<int>    $purchaseStatuses the effective purchase statuses ({@see effectivePurchaseStatuses()})
     * @param list<string> $codCodes
     * @param list<int>    $refundStatuses
     * @param list<int>    $cancelStatuses
     */
    public function decide(
        int $statusId,
        string $paymentCode,
        bool $claimed,
        array $purchaseStatuses,
        array $codCodes,
        array $refundStatuses,
        array $cancelStatuses
    ): string {
        if ($statusId > 0 && in_array($statusId, $refundStatuses, true)) {
            return $claimed ? PurchaseDecision::REFUND : PurchaseDecision::VOID;
        }
        if ($statusId > 0 && in_array($statusId, $cancelStatuses, true)) {
            return $claimed ? PurchaseDecision::CANCEL : PurchaseDecision::VOID;
        }
        if ($claimed) {
            return PurchaseDecision::NONE;
        }
        if ($statusId > 0 && in_array($statusId, $purchaseStatuses, true)) {
            return PurchaseDecision::SEND_STATUS;
        }
        if ($statusId > 0 && $paymentCode !== '' && in_array($paymentCode, $codCodes, true)) {
            return PurchaseDecision::SEND_COD;
        }

        return PurchaseDecision::NONE;
    }

    /**
     * The merchant's purchase statuses, or OpenCart's processing + complete statuses when the
     * merchant left the list empty; never a refund or cancel status.
     *
     * @param list<int> $configured
     * @param list<int> $processing `config_processing_status`
     * @param list<int> $complete   `config_complete_status`
     * @param list<int> $refundStatuses
     * @param list<int> $cancelStatuses
     *
     * @return list<int>
     */
    public static function effectivePurchaseStatuses(array $configured, array $processing, array $complete, array $refundStatuses, array $cancelStatuses): array
    {
        $statuses = $configured !== [] ? $configured : array_merge($processing, $complete);

        return array_values(array_unique(array_diff($statuses, $refundStatuses, $cancelStatuses)));
    }
}
