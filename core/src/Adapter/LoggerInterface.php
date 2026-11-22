<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Adapter;

/**
 * OpenCart's error log (system/storage/logs/error.log), each line prefixed with "AxiTrace".
 */
interface LoggerInterface
{
    /** A failure that stops a feature (a key that cannot be decrypted, an install step that failed). */
    public function critical(string $message): void;

    /** A failure the merchant must see on the settings page. */
    public function error(string $message): void;

    /** Something wrong the extension worked around (a fallback was used). */
    public function warning(string $message): void;

    /** A decision worth tracing (an order deliberately not sent). Written only in debug mode. */
    public function info(string $message): void;
}
