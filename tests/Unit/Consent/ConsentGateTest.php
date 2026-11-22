<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Unit\Consent;

use Axitrace\OpenCart\Core\Consent\ConsentGate;
use Axitrace\OpenCart\Core\Consent\ConsentMode;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Axitrace\OpenCart\Core\Consent\ConsentGate
 * @covers \Axitrace\OpenCart\Core\Consent\ConsentMode
 */
final class ConsentGateTest extends TestCase
{
    public function testDenyValuesAreByteIdenticalToTheSdkFixture(): void
    {
        $fixture = trim((string) file_get_contents(__DIR__ . '/../../fixtures/sdk_deny_values.txt'));
        self::assertSame(json_decode($fixture, true), ConsentGate::DENY_VALUES);
        $js = (string) file_get_contents(__DIR__ . '/../../../assets/axitrace-storefront.js');
        self::assertStringContainsString('var DENY_VALUES = ' . $fixture . ';', $js);
    }

    public function testDecisions(): void
    {
        $gate = new ConsentGate();

        self::assertSame('granted', $gate->decisionFromCookie('policy', '1'));
        self::assertSame('denied', $gate->decisionFromCookie('policy', '0'));
        self::assertNull($gate->decisionFromCookie('policy', null));
        self::assertNull($gate->decisionFromCookie('', '1'));
        self::assertTrue($gate->isGrantSignal('yes'));
        self::assertFalse($gate->isGrantSignal(' Opt-Out '));
    }

    public function testServerGateIsFailClosedInModeAll(): void
    {
        $gate = new ConsentGate();

        self::assertTrue($gate->allowsServerTracking(ConsentMode::OFF, null));
        self::assertTrue($gate->allowsServerTracking(ConsentMode::BROWSER, null));
        self::assertFalse($gate->allowsServerTracking(ConsentMode::ALL, null));
        self::assertFalse($gate->allowsServerTracking(ConsentMode::ALL, 'denied'));
        self::assertTrue($gate->allowsServerTracking(ConsentMode::ALL, 'granted'));
        self::assertSame(ConsentMode::OFF, ConsentMode::fromConfigValue('weird'));
    }
}
