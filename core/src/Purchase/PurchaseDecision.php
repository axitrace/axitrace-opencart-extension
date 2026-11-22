<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Purchase;

/** Output of {@see PurchaseEligibility}. A send decision is stored as `axitrace_order.send_trigger`. */
final class PurchaseDecision
{
    /** The new status is a purchase status: send now. */
    public const SEND_STATUS = 'status';

    /** Cash on delivery payment code, order not refunded or cancelled: send now. */
    public const SEND_COD = 'cod';

    /** A refund status of a sent order: report a full refund. */
    public const REFUND = 'refund';

    /** A cancel status of a sent order: report a cancellation. */
    public const CANCEL = 'cancel';

    /** A refund or cancel status before anything was sent: the order was never a sale. */
    public const VOID = 'void';

    /** Nothing to do (awaiting payment, already sent, unknown status). */
    public const NONE = 'none';

    private function __construct()
    {
    }

    public static function isSend(string $decision): bool
    {
        return $decision === self::SEND_STATUS || $decision === self::SEND_COD;
    }
}
