<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Platform;

use Axitrace\OpenCart\Core\Adapter\LoggerInterface;

/** LoggerInterface on OpenCart's `log` object (system/storage/logs/error.log). Info lines only in debug mode. */
final class OcLogger implements LoggerInterface
{
    /** @var object */
    private $log;

    private bool $debug;

    /**
     * @param object $log OpenCart's `log` registry object
     */
    public function __construct($log, bool $debug)
    {
        $this->log = $log;
        $this->debug = $debug;
    }

    public function critical(string $message): void
    {
        $this->write('CRITICAL', $message);
    }

    public function error(string $message): void
    {
        $this->write('ERROR', $message);
    }

    public function warning(string $message): void
    {
        $this->write('WARNING', $message);
    }

    public function info(string $message): void
    {
        if ($this->debug) {
            $this->write('INFO', $message);
        }
    }

    private function write(string $level, string $message): void
    {
        $this->log->write('AxiTrace ' . $level . ': ' . $message);
    }
}
