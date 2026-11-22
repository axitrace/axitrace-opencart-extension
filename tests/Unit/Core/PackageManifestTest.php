<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Unit\Core;

use Axitrace\OpenCart\Core\Version;
use PHPUnit\Framework\TestCase;

/**
 * oc4/install.json is what the OpenCart 4 installer reads: 4.0.2.3 refuses a package whose name,
 * version, author or link is empty, 4.1.0.4 refuses invalid JSON.
 *
 * @covers \Axitrace\OpenCart\Core\Version
 */
final class PackageManifestTest extends TestCase
{
    public function testInstallJsonIsCompleteAndInStepWithTheCore(): void
    {
        $manifest = json_decode((string) file_get_contents(__DIR__ . '/../../../oc4/install.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($manifest);

        foreach (['name', 'description', 'code', 'version', 'author', 'link'] as $field) {
            self::assertIsString($manifest[$field] ?? null, $field);
            self::assertNotSame('', trim($manifest[$field]), $field);
        }
        self::assertSame(Version::CODE, $manifest['code']);
        self::assertSame(Version::EXTENSION, $manifest['version']);
        self::assertSame('AxiTrace', $manifest['author']);
        self::assertSame('https://axitrace.com/integrations/opencart/', $manifest['link']);
    }

    public function testTheVersionIsSemver(): void
    {
        self::assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', Version::EXTENSION);
    }
}
