<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Unit\Config;

use Axitrace\OpenCart\Core\Adapter\NativeEnvironment;
use PHPUnit\Framework\TestCase;

/**
 * The constant can be defined once per process, so each case runs in its own.
 *
 * @covers \Axitrace\OpenCart\Core\Adapter\NativeEnvironment
 */
final class NativeEnvironmentTest extends TestCase
{
    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testDevModeNeedsTheBooleanTrue(): void
    {
        define('AXITRACE_DEV_MODE', true);

        self::assertTrue((new NativeEnvironment())->isDevMode());
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testAStringOneIsNotDevMode(): void
    {
        define('AXITRACE_DEV_MODE', '1');

        self::assertFalse((new NativeEnvironment())->isDevMode());
    }

    public function testEnvironmentVariablesAreTrimmedAndEmptyIsNull(): void
    {
        putenv('AXITRACE_TEST_ENV_VALUE=  http://localhost:8188  ');
        putenv('AXITRACE_TEST_ENV_EMPTY=   ');
        try {
            $environment = new NativeEnvironment();
            self::assertSame('http://localhost:8188', $environment->env('AXITRACE_TEST_ENV_VALUE'));
            self::assertNull($environment->env('AXITRACE_TEST_ENV_EMPTY'));
            self::assertNull($environment->env('AXITRACE_TEST_ENV_UNSET'));
        } finally {
            putenv('AXITRACE_TEST_ENV_VALUE');
            putenv('AXITRACE_TEST_ENV_EMPTY');
        }
    }
}
