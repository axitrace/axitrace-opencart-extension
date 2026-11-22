<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Unit\Config;

use Axitrace\OpenCart\Core\Adapter\NativeSecureRandom;
use Axitrace\OpenCart\Core\Config\FailureRecorder;
use Axitrace\OpenCart\Core\Config\SecretKeyResult;
use Axitrace\OpenCart\Core\Config\SecretKeyVault;
use Axitrace\OpenCart\Core\Config\VaultException;
use Axitrace\OpenCart\Core\Install\StateStore;
use Axitrace\OpenCart\Tests\Support\FixedClock;
use Axitrace\OpenCart\Tests\Support\SpyLogger;
use Axitrace\OpenCart\Tests\Support\SqliteDb;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Axitrace\OpenCart\Core\Config\SecretKeyVault
 * @covers \Axitrace\OpenCart\Core\Config\SecretKeyResult
 */
final class SecretKeyVaultTest extends TestCase
{
    private const SECRET = 'sk_' . 'live_0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

    private string $storage;

    private SpyLogger $logger;

    private FailureRecorder $failures;

    protected function setUp(): void
    {
        $this->storage = sys_get_temp_dir() . '/axitrace-vault-' . bin2hex(random_bytes(6));
        mkdir($this->storage, 0777, true);
        $this->logger = new SpyLogger();
        $this->failures = new FailureRecorder(new StateStore(SqliteDb::withSchema(), new FixedClock()), $this->logger, new FixedClock());
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->storage);
    }

    public function testCreatesAProtectedKeyFile(): void
    {
        $vault = $this->vault();
        $vault->createKeyFile();

        $directory = $this->storage . '/axitrace';
        self::assertFileExists($directory . '/secret.key');
        self::assertSame(32, filesize($directory . '/secret.key'));
        self::assertSame('0600', substr(sprintf('%o', fileperms($directory . '/secret.key')), -4));
        self::assertStringContainsString('Require all denied', (string) file_get_contents($directory . '/.htaccess'));
        self::assertStringContainsString('Deny from all', (string) file_get_contents($directory . '/.htaccess'));
        self::assertSame('', file_get_contents($directory . '/index.html'));
        self::assertSame(['.htaccess', 'index.html', 'secret.key'], array_values(array_diff((array) scandir($directory), ['.', '..'])));
    }

    public function testRoundTrip(): void
    {
        $vault = $this->vault();
        $vault->createKeyFile();

        $stored = $vault->encrypt(self::SECRET);
        self::assertStringStartsWith('v1:', $stored);
        self::assertStringNotContainsString(self::SECRET, $stored);
        self::assertNotSame($stored, $vault->encrypt(self::SECRET), 'a fresh IV per encryption');

        $result = $vault->decrypt($stored, 0);
        self::assertSame(SecretKeyResult::PRESENT, $result->state());
        self::assertSame(self::SECRET, $result->key());
        self::assertSame([], $this->logger->lines);
    }

    public function testAnExistingKeyFileIsKept(): void
    {
        $vault = $this->vault();
        $vault->createKeyFile();
        $stored = $vault->encrypt(self::SECRET);

        $vault->createKeyFile();

        self::assertSame(self::SECRET, $vault->decrypt($stored, 0)->key());
    }

    public function testNothingStoredIsAbsent(): void
    {
        $result = $this->vault()->decrypt('  ', 0);

        self::assertSame(SecretKeyResult::ABSENT, $result->state());
        self::assertNull($result->key());
        self::assertSame([], $this->logger->lines);
    }

    public function testAMissingKeyFileIsACriticalFailureAndTheKeyIsAbsent(): void
    {
        $vault = $this->vault();
        $vault->createKeyFile();
        $stored = $vault->encrypt(self::SECRET);
        unlink($this->storage . '/axitrace/secret.key');

        $result = $vault->decrypt($stored, 2);

        self::assertSame(SecretKeyResult::UNDECRYPTABLE, $result->state());
        self::assertNull($result->key());
        self::assertCount(1, $this->logger->messages('critical'));
        self::assertStringContainsString('missing or unreadable', $this->logger->messages('critical')[0]);
        self::assertSame(SecretKeyVault::FAILURE_CODE, $this->failures->all(2)[0]['code']);
        self::assertSame([], $this->failures->all(0), 'recorded for the store that failed only');
    }

    public function testAReplacedKeyFileDoesNotDecrypt(): void
    {
        $vault = $this->vault();
        $vault->createKeyFile();
        $stored = $vault->encrypt(self::SECRET);
        file_put_contents($this->storage . '/axitrace/secret.key', str_repeat("\x01", 32));

        $result = $vault->decrypt($stored, 0);

        self::assertSame(SecretKeyResult::UNDECRYPTABLE, $result->state());
        self::assertStringContainsString('key file changed', $this->logger->messages('critical')[0]);
    }

    /**
     * @return array<string, array{string}>
     */
    public function corruptValues(): array
    {
        return [
            'plain key' => [self::SECRET],
            'unknown version' => ['v2:00:00:00'],
            'not hex' => ['v1:zz:zz:zz'],
            'short iv' => ['v1:0011:' . str_repeat('00', 16) . ':00'],
        ];
    }

    /**
     * @dataProvider corruptValues
     */
    public function testACorruptValueIsUndecryptable(string $stored): void
    {
        $vault = $this->vault();
        $vault->createKeyFile();

        self::assertSame(SecretKeyResult::UNDECRYPTABLE, $vault->decrypt($stored, 0)->state());
        self::assertCount(1, $this->logger->messages('critical'));
    }

    public function testATamperedCiphertextIsUndecryptable(): void
    {
        $vault = $this->vault();
        $vault->createKeyFile();
        $parts = explode(':', $vault->encrypt(self::SECRET));
        $parts[3] = substr($parts[3], 0, -2) . ($parts[3][-2] === 'a' ? 'b' : 'a') . $parts[3][-1];

        self::assertSame(SecretKeyResult::UNDECRYPTABLE, $vault->decrypt(implode(':', $parts), 0)->state());
    }

    public function testASuccessfulDecryptClearsTheRecordedFailure(): void
    {
        $vault = $this->vault();
        $vault->createKeyFile();
        $vault->decrypt('v1:broken', 0);
        self::assertCount(1, $this->failures->all(0));

        $vault->decrypt($vault->encrypt(self::SECRET), 0);

        self::assertSame([], $this->failures->all(0));
    }

    public function testEncryptWithoutAKeyFileThrows(): void
    {
        $this->expectException(VaultException::class);
        try {
            $this->vault()->encrypt(self::SECRET);
        } catch (VaultException $e) {
            self::assertSame('error_key_file', $e->messageKey());

            throw $e;
        }
    }

    public function testEncryptRefusesAMalformedKey(): void
    {
        $vault = $this->vault();
        $vault->createKeyFile();

        $this->expectException(\InvalidArgumentException::class);
        $vault->encrypt('sk_live_short');
    }

    public function testAnUnwritableDirectoryThrows(): void
    {
        $locked = $this->storage . '/locked';
        mkdir($locked, 0500);
        if (is_writable($locked)) {
            self::markTestSkipped('Running as a user that ignores directory permissions.');
        }

        $vault = new SecretKeyVault($locked . '/axitrace', $this->failures, new NativeSecureRandom());

        $this->expectException(VaultException::class);
        set_error_handler(static function (): bool {
            return true;
        });
        try {
            $vault->createKeyFile();
        } finally {
            restore_error_handler();
            chmod($locked, 0700);
        }
    }

    public function testDeleteRemovesTheKeyDirectory(): void
    {
        $vault = $this->vault();
        $vault->createKeyFile();

        $vault->deleteKeyFile();

        self::assertDirectoryDoesNotExist($this->storage . '/axitrace');
        self::assertFalse($vault->hasUsableKeyFile());
    }

    private function vault(): SecretKeyVault
    {
        return new SecretKeyVault($this->storage . '/axitrace/', $this->failures, new NativeSecureRandom());
    }

    private function removeTree(string $path): void
    {
        if (!file_exists($path)) {
            return;
        }
        if (is_dir($path)) {
            chmod($path, 0700);
            foreach (array_diff((array) scandir($path), ['.', '..']) as $entry) {
                $this->removeTree($path . '/' . $entry);
            }
            rmdir($path);

            return;
        }
        unlink($path);
    }
}
