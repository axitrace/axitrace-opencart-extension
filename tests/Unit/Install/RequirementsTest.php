<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Unit\Install;

use Axitrace\OpenCart\Core\Install\Requirements;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Axitrace\OpenCart\Core\Install\Requirements
 */
final class RequirementsTest extends TestCase
{
    public function testAllMet(): void
    {
        self::assertSame([], Requirements::unmet(70400, '7.4.0', self::functions(['curl_init', 'openssl_encrypt'])));
        self::assertSame([], Requirements::unmetHere());
    }

    public function testPhpBelowTheFloor(): void
    {
        self::assertSame(
            [Requirements::ERROR_PHP_VERSION => ['required' => '7.4', 'current' => '7.3.33']],
            Requirements::unmet(70333, '7.3.33', self::functions(['curl_init', 'openssl_encrypt']))
        );
    }

    public function testMissingExtensions(): void
    {
        self::assertSame(
            [Requirements::ERROR_CURL => [], Requirements::ERROR_OPENSSL => []],
            Requirements::unmet(80300, '8.3.0', self::functions([]))
        );
    }

    public function testTheFileParsesWithoutPhp74Syntax(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../../../core/src/Install/Requirements.php');

        self::assertDoesNotMatchRegularExpression('/\b(?:private|public|protected)\s+\??[A-Za-z\\\\]+\s+\$/', $source, 'no typed properties');
        self::assertDoesNotMatchRegularExpression('/\bfn\s*\(/', $source, 'no arrow functions');
    }

    /**
     * @param list<string> $available
     *
     * @return callable(string): bool
     */
    private static function functions(array $available): callable
    {
        return static function (string $name) use ($available): bool {
            return in_array($name, $available, true);
        };
    }
}
