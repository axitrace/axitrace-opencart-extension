<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Config;

use Axitrace\OpenCart\Core\Adapter\SecureRandomInterface;
use Axitrace\OpenCart\Core\Support\ErrorText;

/**
 * Keeps the workspace secret key encrypted in the OpenCart settings (A12). AES-256-GCM with a key
 * of 32 random bytes in `DIR_STORAGE/axitrace/secret.key`, created at install with mode 0600 in a
 * directory that also gets a deny-all `.htaccess` and an empty `index.html`. OpenCart's own
 * `config_encryption` is not used: OpenCart 4.1 no longer has it.
 *
 * Stored format: `v1:<iv hex>:<tag hex>:<ciphertext hex>`.
 *
 * A key file that is missing or unreadable, or a value that does not decrypt, is logged as
 * critical with its cause, recorded as the store's failure (the settings page asks to re-enter the
 * key) and read as {@see SecretKeyResult::undecryptable()}: costs and refunds switch off, tracking
 * continues.
 */
final class SecretKeyVault
{
    public const FAILURE_CODE = 'secret_key_decrypt';

    public const KEY_FILE_NAME = 'secret.key';
    public const KEY_LENGTH = 32;

    private const CIPHER = 'aes-256-gcm';
    private const FORMAT = 'v1';
    private const IV_LENGTH = 12;
    private const TAG_LENGTH = 16;
    /** Additional authenticated data: a ciphertext made for another purpose never decrypts here. */
    private const AAD = 'axitrace-opencart-secret-key';

    private const HTACCESS = "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order deny,allow\n    Deny from all\n</IfModule>\n";

    private string $directory;

    private FailureRecorder $failures;

    private SecureRandomInterface $random;

    /**
     * @param string $directory the key directory, `DIR_STORAGE . 'axitrace'`
     */
    public function __construct(string $directory, FailureRecorder $failures, SecureRandomInterface $random)
    {
        $this->directory = rtrim($directory, '/\\');
        $this->failures = $failures;
        $this->random = $random;
    }

    public function keyFilePath(): string
    {
        return $this->directory . '/' . self::KEY_FILE_NAME;
    }

    public function hasUsableKeyFile(): bool
    {
        return $this->readKeyFile() !== null;
    }

    /**
     * Creates the key directory and the key file. An existing valid key file is kept, so a
     * reinstall never orphans stored ciphertexts.
     *
     * @throws VaultException when the directory or the file cannot be written
     */
    public function createKeyFile(): void
    {
        if (!is_dir($this->directory) && !mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            throw new VaultException(sprintf('Cannot create the AxiTrace key directory %s.', $this->directory), 'error_key_file');
        }
        $this->writeGuardFile('.htaccess', self::HTACCESS);
        $this->writeGuardFile('index.html', '');

        if ($this->readKeyFile() !== null) {
            return;
        }

        $key = $this->random->bytes(self::KEY_LENGTH);
        if (strlen($key) !== self::KEY_LENGTH) {
            throw new VaultException('The random source returned a key of the wrong length.', 'error_key_file');
        }

        $path = $this->keyFilePath();
        $temporary = $path . '.' . bin2hex($this->random->bytes(6)) . '.tmp';
        $previousUmask = umask(0077);
        try {
            if (file_put_contents($temporary, $key, LOCK_EX) !== self::KEY_LENGTH) {
                throw new VaultException(sprintf('Cannot write the AxiTrace key file %s.', $path), 'error_key_file');
            }
            chmod($temporary, 0600);
            if (!rename($temporary, $path)) {
                throw new VaultException(sprintf('Cannot move the AxiTrace key file into %s.', $path), 'error_key_file');
            }
        } finally {
            umask($previousUmask);
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    /** Removes the key file and its directory guard files (uninstall). */
    public function deleteKeyFile(): void
    {
        foreach ([self::KEY_FILE_NAME, '.htaccess', 'index.html'] as $file) {
            $path = $this->directory . '/' . $file;
            if (is_file($path)) {
                unlink($path);
            }
        }
        if (is_dir($this->directory) && count((array) scandir($this->directory)) <= 2) {
            rmdir($this->directory);
        }
    }

    /**
     * Encrypts a secret key the caller has validated.
     *
     * @throws VaultException when the key file is missing or unreadable
     */
    public function encrypt(string $secretKey): string
    {
        if (preg_match(ExtensionConfig::SECRET_KEY_PATTERN, $secretKey) !== 1) {
            throw new \InvalidArgumentException('The secret key does not have the sk_live_ format.');
        }

        $key = $this->readKeyFile();
        if ($key === null) {
            throw new VaultException(sprintf('The AxiTrace key file %s is missing or unreadable.', $this->keyFilePath()), 'error_key_file');
        }

        $iv = $this->random->bytes(self::IV_LENGTH);
        $tag = '';
        $ciphertext = openssl_encrypt($secretKey, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag, self::AAD, self::TAG_LENGTH);
        if ($ciphertext === false || strlen($tag) !== self::TAG_LENGTH) {
            throw new VaultException('openssl_encrypt failed for the secret key.', 'error_key_file');
        }

        return self::FORMAT . ':' . bin2hex($iv) . ':' . bin2hex($tag) . ':' . bin2hex($ciphertext);
    }

    public function decrypt(string $stored, int $storeId): SecretKeyResult
    {
        $stored = trim($stored);
        if ($stored === '') {
            return SecretKeyResult::absent();
        }

        try {
            $key = $this->readKeyFile();
            if ($key === null) {
                return $this->fail(sprintf('The AxiTrace key file %s is missing or unreadable; re-enter the secret key. Purchases are sent without costs and refunds are off until then.', $this->keyFilePath()), $storeId);
            }

            $parts = explode(':', $stored);
            if (count($parts) !== 4 || $parts[0] !== self::FORMAT || !self::isHex($parts[1], self::IV_LENGTH) || !self::isHex($parts[2], self::TAG_LENGTH) || !self::isHex($parts[3], null)) {
                return $this->fail('The stored AxiTrace secret key is corrupt; re-enter the secret key. Purchases are sent without costs and refunds are off until then.', $storeId);
            }

            $plaintext = openssl_decrypt((string) hex2bin($parts[3]), self::CIPHER, $key, OPENSSL_RAW_DATA, (string) hex2bin($parts[1]), (string) hex2bin($parts[2]), self::AAD);
        } catch (\Throwable $e) {
            return $this->fail(sprintf('The AxiTrace secret key could not be decrypted (%s: %s); re-enter the secret key.', get_class($e), ErrorText::message($e)), $storeId);
        }

        if (!is_string($plaintext) || preg_match(ExtensionConfig::SECRET_KEY_PATTERN, $plaintext) !== 1) {
            return $this->fail('The AxiTrace secret key could not be decrypted, most likely because the key file changed; re-enter the secret key. Purchases are sent without costs and refunds are off until then.', $storeId);
        }

        $this->failures->clear(self::FAILURE_CODE, $storeId);

        return SecretKeyResult::present($plaintext);
    }

    private function fail(string $message, int $storeId): SecretKeyResult
    {
        $this->failures->record(self::FAILURE_CODE, $message, $storeId, true);

        return SecretKeyResult::undecryptable();
    }

    private function readKeyFile(): ?string
    {
        $path = $this->keyFilePath();
        if (!is_file($path) || !is_readable($path)) {
            return null;
        }

        $key = file_get_contents($path);

        return is_string($key) && strlen($key) === self::KEY_LENGTH ? $key : null;
    }

    private function writeGuardFile(string $name, string $content): void
    {
        $path = $this->directory . '/' . $name;
        if (is_file($path)) {
            return;
        }
        if (file_put_contents($path, $content) === false) {
            throw new VaultException(sprintf('Cannot write %s.', $path), 'error_key_file');
        }
    }

    private static function isHex(string $value, ?int $bytes): bool
    {
        if ($value === '' || strlen($value) % 2 !== 0 || !ctype_xdigit($value)) {
            return false;
        }

        return $bytes === null || strlen($value) === $bytes * 2;
    }
}
