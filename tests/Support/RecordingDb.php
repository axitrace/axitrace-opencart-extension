<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Support;

use Axitrace\OpenCart\Core\Adapter\DbGatewayInterface;

/** Records statements without running them; selects return nothing. */
final class RecordingDb implements DbGatewayInterface
{
    /** @var list<string> */
    public array $statements = [];

    private string $prefix;

    public function __construct(string $prefix = 'oc_')
    {
        $this->prefix = $prefix;
    }

    public function prefix(): string
    {
        return $this->prefix;
    }

    public function execute(string $sql): void
    {
        $this->statements[] = $sql;
    }

    public function update(string $sql): int
    {
        $this->statements[] = $sql;

        return 0;
    }

    public function select(string $sql): array
    {
        $this->statements[] = $sql;

        return [];
    }

    public function escape(string $value): string
    {
        return addslashes($value);
    }

    public function lastInsertId(): int
    {
        return 0;
    }
}
