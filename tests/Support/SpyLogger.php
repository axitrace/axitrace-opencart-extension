<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Support;

use Axitrace\OpenCart\Core\Adapter\LoggerInterface;

final class SpyLogger implements LoggerInterface
{
    /** @var list<array{string, string}> level, message */
    public array $lines = [];

    public function critical(string $message): void
    {
        $this->lines[] = ['critical', $message];
    }

    public function error(string $message): void
    {
        $this->lines[] = ['error', $message];
    }

    public function warning(string $message): void
    {
        $this->lines[] = ['warning', $message];
    }

    public function info(string $message): void
    {
        $this->lines[] = ['info', $message];
    }

    /**
     * @return list<string>
     */
    public function messages(string $level): array
    {
        $messages = [];
        foreach ($this->lines as $line) {
            if ($line[0] === $level) {
                $messages[] = $line[1];
            }
        }

        return $messages;
    }
}
