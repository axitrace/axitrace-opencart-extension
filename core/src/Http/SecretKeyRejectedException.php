<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Http;

/**
 * AxiTrace answered 401 to a request that carried the configured secret key: the key is wrong,
 * revoked, or belongs to another workspace. Retrying with the same key can never succeed, so a
 * purchase is resent once without the key (and without costs) and a refund is parked until the
 * merchant fixes the key.
 */
final class SecretKeyRejectedException extends \RuntimeException
{
}
