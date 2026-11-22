<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Unit\Core;

use PHPUnit\Framework\TestCase;

/**
 * Rules every core file follows: GPL header, strict types, namespace matching its path (the
 * core autoloader depends on it), no OpenCart symbol (the core is platform-neutral).
 *
 * @coversNothing
 */
final class CoreSourceRulesTest extends TestCase
{
    private const OPENCART_SYMBOLS = '/\b(?:DIR_[A-Z]+|DB_PREFIX|HTTP_SERVER|HTTPS_SERVER|VERSION)\b(?!\s*=)|\$this->(?:registry|load|session|request|response|language|model_[a-z_]+)\b|\bOpencart\\\\|\bModel[A-Z][A-Za-z]+\b|\bController[A-Z][A-Za-z]+\b/';

    /**
     * @return array<string, array{string}>
     */
    public function coreFiles(): array
    {
        $root = realpath(__DIR__ . '/../../../core');
        self::assertIsString($root);

        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                $files[substr($file->getPathname(), strlen($root) + 1)] = [$file->getPathname()];
            }
        }
        ksort($files);

        return $files;
    }

    /**
     * @dataProvider coreFiles
     */
    public function testHeaderAndStrictTypes(string $path): void
    {
        $source = (string) file_get_contents($path);

        self::assertStringStartsWith("<?php\n// SPDX-License-Identifier: GPL-3.0-or-later\n\ndeclare(strict_types=1);\n", $source);
    }

    /**
     * @dataProvider coreFiles
     */
    public function testNamespaceMatchesThePath(string $path): void
    {
        if (basename($path) === 'autoload.php') {
            self::assertStringNotContainsString('namespace ', (string) file_get_contents($path), 'the loader lives in the global namespace');

            return;
        }
        $source = (string) file_get_contents($path);
        $relative = substr($path, strpos($path, '/core/src/') + strlen('/core/src/'), -4);
        $expectedNamespace = 'Axitrace\\OpenCart\\Core' . (dirname($relative) === '.' ? '' : '\\' . str_replace('/', '\\', dirname($relative)));

        self::assertStringContainsString('namespace ' . $expectedNamespace . ";\n", $source);
        self::assertMatchesRegularExpression('/^(?:final class|interface|abstract class|class) ' . preg_quote(basename($relative), '/') . '\b/m', $source);
    }

    /**
     * @dataProvider coreFiles
     */
    public function testUsesNoOpenCartSymbol(string $path): void
    {
        $code = '';
        foreach (token_get_all((string) file_get_contents($path)) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $code .= is_array($token) ? $token[1] : $token;
        }

        self::assertDoesNotMatchRegularExpression(self::OPENCART_SYMBOLS, $code);
    }
}
