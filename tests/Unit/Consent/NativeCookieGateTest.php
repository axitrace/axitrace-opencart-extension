<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Unit\Consent;

use Axitrace\OpenCart\Core\Consent\NativeCookieGate;
use PHPUnit\Framework\TestCase;

final class NativeCookieGateTest extends TestCase
{
    public function testOpenCart3AndAStoreWithoutAPolicyPageAreNeverGated(): void
    {
        self::assertFalse(NativeCookieGate::closed(false, 4, []));
        self::assertFalse(NativeCookieGate::closed(true, 0, []));
    }

    public function testClosedUntilTheShopperAgreed(): void
    {
        self::assertTrue(NativeCookieGate::closed(true, 4, []));
        self::assertTrue(NativeCookieGate::closed(true, 4, ['policy' => '0']));
    }

    /** The httpOnly policy cookie is read on the server: an agreed shopper is tracked on every later page. */
    public function testOpenOnceThePolicyCookieIsAGrant(): void
    {
        self::assertFalse(NativeCookieGate::closed(true, 4, ['policy' => '1']));
    }
}
