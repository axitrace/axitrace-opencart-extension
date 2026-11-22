<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Unit\Snapshot;

use Axitrace\OpenCart\Core\Consent\ConsentGate;
use Axitrace\OpenCart\Core\Normalizer\ClickIdReader;
use Axitrace\OpenCart\Core\Snapshot\SnapshotBuilder;
use Axitrace\OpenCart\Tests\Support\FakeRequest;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Axitrace\OpenCart\Core\Snapshot\SnapshotBuilder
 * @covers \Axitrace\OpenCart\Core\Normalizer\ClickIdReader
 */
final class SnapshotTest extends TestCase
{
    private const NOW_MS = 1795000000000;

    public function testCapturesValidatedBrowserIds(): void
    {
        $request = new FakeRequest([
            'vt_vid' => 'vid_12345678',
            'vt_sid' => 'bad id!',
            '_fbp' => 'fb.1.1700000000000.42',
            '_fbc' => 'fb.1.1700000000000.AbC_1',
            '_ga' => 'GA1.1.123.456',
            '_ga_X1' => 'GS1.1.17000.1',
            'policy' => '1',
            '_gbraid' => 'v2|' . (self::NOW_MS - 1000) . '|GB1',
        ], ['gclid' => 'G1', 'fbclid' => 'F1'], '203.0.113.7', 'UA', 'https://shop.example.com/index.php');

        $snapshot = (new SnapshotBuilder(new ClickIdReader(), new ConsentGate()))->build($request, 'policy', self::NOW_MS);

        self::assertSame('vid_12345678', $snapshot['visitorId']);
        self::assertArrayNotHasKey('sessionId', $snapshot, 'malformed values are left out');
        self::assertSame('GS1.1.17000.1', $snapshot['gaSession']);
        self::assertSame(['fbclid' => 'F1', 'gbraid' => 'GB1', 'gclid' => 'G1'], $snapshot['clickIds']);
        self::assertSame('granted', $snapshot['consent']);
        self::assertSame('203.0.113.7', $snapshot['clientIp']);
        self::assertSame('https://shop.example.com/index.php', $snapshot['landingUrl']);
    }

    public function testExpiredAndStaleClickIds(): void
    {
        $reader = new ClickIdReader();
        $old = 'v2|' . (self::NOW_MS - 91 * 86400000) . '|OLD';

        self::assertSame([], $reader->read(['_gclid' => $old], [], self::NOW_MS));
        self::assertSame([], $reader->read(['_gclid' => $old], ['gclid' => 'OLD'], self::NOW_MS), 'a bookmarked landing URL of an expired click');
        self::assertSame(['msclkid' => 'M1'], $reader->read(['_uetmsclkid' => '_uetM1'], [], self::NOW_MS));
    }

    public function testFallbackFromTheOrderRowAndRetention(): void
    {
        self::assertSame(['clientIp' => '198.51.100.1', 'userAgent' => 'UA'], SnapshotBuilder::fromOrderRow('172.18.0.1', '198.51.100.1, 10.0.0.1', 'UA'));
        self::assertSame(['clientIp' => '172.18.0.1'], SnapshotBuilder::fromOrderRow('172.18.0.1', '', ''));

        $kept = SnapshotBuilder::withoutPersonalData(['consent' => 'granted', 'clientIp' => '1.1.1.1', 'clickIds' => ['gclid' => 'x'], 'lineOptions' => []]);
        self::assertSame(['consent' => 'granted', 'lineOptions' => []], $kept);
    }

    public function testEncodedSnapshotCannotCloseAnHtmlElement(): void
    {
        $json = SnapshotBuilder::encode(['landingUrl' => 'https://shop.example.com/?q=</script><img src=x onerror=1>&a=\'"']);

        self::assertStringNotContainsString('<', $json);
        self::assertStringNotContainsString('>', $json);
        self::assertStringNotContainsString("'", $json);
        self::assertSame('https://shop.example.com/?q=</script><img src=x onerror=1>&a=\'"', SnapshotBuilder::decode($json)['landingUrl'] ?? null);
    }

    public function testLineOptionsRoundTrip(): void
    {
        $snapshot = SnapshotBuilder::withLineOptions([], [['productId' => 42, 'optionValueIds' => [40, 31]]]);
        $decoded = SnapshotBuilder::decode(SnapshotBuilder::encode($snapshot));

        self::assertSame([['productId' => 42, 'optionValueIds' => [40, 31]]], SnapshotBuilder::lineOptions($decoded));
        self::assertSame([], SnapshotBuilder::lineOptions(null));
        self::assertNull(SnapshotBuilder::decode('not json'));
    }
}
