<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Admin;

/**
 * Result of validating the settings form of one store.
 *
 * {@see values()} holds every setting key except the secret key, normalised and ready for
 * ConfigStoreInterface::replaceAll(). Because OpenCart's editSetting() replaces every key of the
 * code, the caller must add ExtensionConfig::SECRET_KEY itself: the new ciphertext when
 * {@see secretKey()} is not null, the stored ciphertext otherwise (or '' when
 * {@see clearSecretKey()} is true).
 */
final class SettingsValidation
{
    /** @var array<string, string> */
    private array $values;

    /** @var array<string, string> field key => language key */
    private array $errors;

    /** @var array<string, string> field key => language key */
    private array $warnings;

    private ?string $secretKey;

    private bool $clearSecretKey;

    /**
     * @param array<string, string> $values
     * @param array<string, string> $errors
     * @param array<string, string> $warnings
     */
    public function __construct(array $values, array $errors, array $warnings, ?string $secretKey, bool $clearSecretKey)
    {
        $this->values = $values;
        $this->errors = $errors;
        $this->warnings = $warnings;
        $this->secretKey = $secretKey;
        $this->clearSecretKey = $clearSecretKey;
    }

    /** True when nothing blocks the save (warnings do not). */
    public function isValid(): bool
    {
        return $this->errors === [];
    }

    /**
     * @return array<string, string>
     */
    public function values(): array
    {
        return $this->values;
    }

    /**
     * Problems that block the save, keyed by setting key.
     *
     * @return array<string, string>
     */
    public function errors(): array
    {
        return $this->errors;
    }

    /**
     * Problems the save worked around (a refused tracking domain is saved as stat.axitrace.com).
     *
     * @return array<string, string>
     */
    public function warnings(): array
    {
        return $this->warnings;
    }

    /** A new secret key typed into the form, already format-checked; null keeps the stored one. */
    public function secretKey(): ?string
    {
        return $this->secretKey;
    }

    public function clearSecretKey(): bool
    {
        return $this->clearSecretKey;
    }
}
