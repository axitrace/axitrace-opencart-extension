<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Unit\Platform;

/** OpenCart's session object: `start()` reads the stored session, `close()` writes the whole of it. */
final class FakeSession
{
    /** @var array<string, mixed> */
    public array $data;

    /** @var array<string, mixed> what other requests see */
    public array $stored;

    /** @param array<string, mixed> $data */
    public function __construct(array $data = [])
    {
        $this->data = $data;
        $this->stored = $data;
    }

    public function getId(): string
    {
        return str_repeat('a', 26);
    }

    public function start(string $id = ''): string
    {
        $this->data = $this->stored;

        return $id;
    }

    public function close(): void
    {
        $this->stored = $this->data;
    }
}
