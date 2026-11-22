<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Config;

/**
 * The secret key of one store as the vault could read it. Callers use {@see key()} only: absent
 * and undecryptable both mean "send without costs, no refunds".
 */
final class SecretKeyResult
{
    /** No secret key saved for the store. */
    public const ABSENT = 'absent';

    /** A valid secret key is available. */
    public const PRESENT = 'present';

    /** A key is saved but the key file is missing or changed, or the value is corrupt: re-enter it. */
    public const UNDECRYPTABLE = 'undecryptable';

    private string $state;

    private ?string $key;

    private function __construct(string $state, ?string $key)
    {
        $this->state = $state;
        $this->key = $key;
    }

    public static function absent(): self
    {
        return new self(self::ABSENT, null);
    }

    public static function present(string $key): self
    {
        return new self(self::PRESENT, $key);
    }

    public static function undecryptable(): self
    {
        return new self(self::UNDECRYPTABLE, null);
    }

    public function state(): string
    {
        return $this->state;
    }

    public function key(): ?string
    {
        return $this->key;
    }

    public function isPresent(): bool
    {
        return $this->state === self::PRESENT;
    }
}
