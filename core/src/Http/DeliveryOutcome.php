<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Http;

/** What a server-to-server delivery attempt means for the event. */
final class DeliveryOutcome
{
    /** 2xx: AxiTrace accepted the event. */
    public const SENT = 'sent';

    /** No response, 408, 429, 5xx (or an unexpected status): queue and retry later. */
    public const RETRY = 'retry';

    /** 400, 413, 415: the payload itself is refused; a retry would get the same answer. */
    public const REJECTED = 'rejected';

    /** 401 without a secret key: the public key is unknown to AxiTrace. */
    public const PUBLIC_KEY_REJECTED = 'public_key_rejected';

    private function __construct()
    {
    }

    public static function isFinalFailure(string $outcome): bool
    {
        return $outcome === self::REJECTED || $outcome === self::PUBLIC_KEY_REJECTED;
    }
}
