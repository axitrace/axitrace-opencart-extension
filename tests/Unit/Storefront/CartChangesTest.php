<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Unit\Storefront;

use Axitrace\OpenCart\Core\Storefront\CartChanges;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Axitrace\OpenCart\Core\Storefront\CartChanges
 */
final class CartChangesTest extends TestCase
{
    public function testWithoutASnapshotTheCartIsOnlyRecorded(): void
    {
        $changes = CartChanges::compare(null, 'guest', ['c1' => 2]);

        self::assertSame([], $changes->additions());
        self::assertSame(['owner' => 'guest', 'lines' => ['c1' => 2]], $changes->snapshot());
    }

    public function testANewLineAndAGrownLineAreAdditionsOfTheDifference(): void
    {
        $previous = ['owner' => 'guest', 'lines' => ['c1' => 1, 'c2' => 3]];

        $changes = CartChanges::compare($previous, 'guest', ['c1' => 3, 'c2' => 3, 'c7' => 1]);

        self::assertSame(['c1' => 2, 'c7' => 1], $changes->additions());
    }

    public function testRemovedOrReducedLinesAreNotAdditions(): void
    {
        $previous = ['owner' => 'guest', 'lines' => ['c1' => 4, 'c2' => 1]];

        $changes = CartChanges::compare($previous, 'guest', ['c1' => 2, 'c9' => 0]);

        self::assertSame([], $changes->additions());
        self::assertSame(['c1' => 2], $changes->snapshot()['lines']);
    }

    public function testALoginOrLogoutOnlyRecordsTheMergedCart(): void
    {
        $previous = ['owner' => 'guest', 'lines' => ['c1' => 1]];

        $changes = CartChanges::compare($previous, 'customer:12', ['c1' => 1, 'c4' => 5]);

        self::assertSame([], $changes->additions(), 'a saved cart restored at login is not an add to cart');
        self::assertSame('customer:12', $changes->snapshot()['owner']);
    }

    public function testAMalformedSnapshotIsTreatedAsNone(): void
    {
        self::assertSame([], CartChanges::compare('x', 'guest', ['c1' => 1])->additions());
        self::assertSame([], CartChanges::compare(['owner' => 'guest', 'lines' => 'x'], 'guest', ['c1' => 1])->additions());
        self::assertSame(['c1' => 1], CartChanges::compare(['owner' => 'guest', 'lines' => ['c1' => 'x']], 'guest', ['c1' => 1])->additions());
    }

    public function testLineKeys(): void
    {
        self::assertSame('c15', CartChanges::lineKey(['cart_id' => '15', 'product_id' => '40']));
        self::assertSame('p40', CartChanges::lineKey(['product_id' => '40']));
        $a = CartChanges::lineKey(['product_id' => 40, 'option' => [['product_option_id' => 1, 'product_option_value_id' => 2], ['product_option_id' => 3, 'product_option_value_id' => 4]]]);
        $b = CartChanges::lineKey(['product_id' => 40, 'option' => [['product_option_id' => 3, 'product_option_value_id' => 4], ['product_option_id' => 1, 'product_option_value_id' => 2]]]);
        self::assertSame($a, $b);
        self::assertStringStartsWith('p40:', $a);
    }
}
