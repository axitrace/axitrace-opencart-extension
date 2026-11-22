<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Adapter;

/**
 * Outcome of one HTTP request. Status 0 means no HTTP response arrived (DNS, connect, TLS,
 * timeout); {@see error()} then says why.
 */
final class HttpResponse
{
    private int $status;

    /** @var array<string, string> lowercased names; the last value of a repeated header */
    private array $headers;

    private string $body;

    private string $error;

    /**
     * @param array<string, string> $headers
     */
    public function __construct(int $status, array $headers = [], string $body = '', string $error = '')
    {
        $lower = [];
        foreach ($headers as $name => $value) {
            $lower[strtolower($name)] = $value;
        }
        $this->status = $status;
        $this->headers = $lower;
        $this->body = $body;
        $this->error = $error;
    }

    public static function transportError(string $error): self
    {
        return new self(0, [], '', $error);
    }

    public function status(): int
    {
        return $this->status;
    }

    public function isTransportError(): bool
    {
        return $this->status === 0;
    }

    /**
     * @return array<string, string>
     */
    public function headers(): array
    {
        return $this->headers;
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function body(): string
    {
        return $this->body;
    }

    public function error(): string
    {
        return $this->error;
    }
}
