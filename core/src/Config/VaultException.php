<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Config;

/**
 * The key file could not be created or read when a secret key had to be encrypted. Carries the
 * language key the admin page shows.
 */
final class VaultException extends \RuntimeException
{
    private string $messageKey;

    public function __construct(string $message, string $messageKey, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
        $this->messageKey = $messageKey;
    }

    public function messageKey(): string
    {
        return $this->messageKey;
    }
}
