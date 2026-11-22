<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Unit\Config;

use Axitrace\OpenCart\Core\Config\TrackingDomainPolicy;
use Axitrace\OpenCart\Tests\Support\FakeHostResolver;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Axitrace\OpenCart\Core\Config\TrackingDomainPolicy
 */
final class TrackingDomainPolicyTest extends TestCase
{
    /**
     * @return array<string, array{string, ?string}>
     */
    public function domains(): array
    {
        return [
            'default' => ['stat.axitrace.com', null],
            'custom host' => ['track.example-shop.com', null],
            'upper case and spaces' => ['  Track.Example-Shop.COM ', null],
            'https scheme' => ['https://track.example-shop.com', TrackingDomainPolicy::ERROR_INVALID_HOST],
            'http scheme' => ['http://track.example-shop.com', TrackingDomainPolicy::ERROR_INSECURE_SCHEME],
            'javascript scheme' => ['javascript:alert(1)', TrackingDomainPolicy::ERROR_INVALID_HOST],
            'path' => ['track.example-shop.com/collect', TrackingDomainPolicy::ERROR_INVALID_HOST],
            'port' => ['track.example-shop.com:8443', TrackingDomainPolicy::ERROR_INVALID_HOST],
            'credentials' => ['user@track.example-shop.com', TrackingDomainPolicy::ERROR_INVALID_HOST],
            'single label' => ['localhost', TrackingDomainPolicy::ERROR_INVALID_HOST],
            'ipv4 literal' => ['10.0.0.5', TrackingDomainPolicy::ERROR_IP_LITERAL],
            'public ipv4 literal' => ['8.8.8.8', TrackingDomainPolicy::ERROR_IP_LITERAL],
            'ipv6 literal' => ['[::1]', TrackingDomainPolicy::ERROR_IP_LITERAL],
            'ipv6 link local' => ['fe80::1', TrackingDomainPolicy::ERROR_IP_LITERAL],
            'unresolvable' => ['nowhere.example-shop.com', TrackingDomainPolicy::ERROR_UNRESOLVABLE],
            'resolves to private' => ['internal.example-shop.com', TrackingDomainPolicy::ERROR_PRIVATE_ADDRESS],
            'resolves to loopback' => ['loop.example-shop.com', TrackingDomainPolicy::ERROR_PRIVATE_ADDRESS],
            'one of several private' => ['mixed.example-shop.com', TrackingDomainPolicy::ERROR_PRIVATE_ADDRESS],
        ];
    }

    /**
     * @dataProvider domains
     */
    public function testChecksTheDomain(string $domain, ?string $expected): void
    {
        $policy = new TrackingDomainPolicy(self::resolver());

        self::assertSame($expected, $policy->check($domain));
    }

    public function testTheDefaultDomainIsNeverLookedUp(): void
    {
        $resolver = self::resolver();
        (new TrackingDomainPolicy($resolver))->check('stat.axitrace.com');

        self::assertSame([], $resolver->lookups);
    }

    public function testShapeOnlyCheckSkipsDns(): void
    {
        $resolver = self::resolver();
        $policy = new TrackingDomainPolicy($resolver);

        self::assertNull($policy->check('internal.example-shop.com', false));
        self::assertSame(TrackingDomainPolicy::ERROR_IP_LITERAL, $policy->check('10.0.0.5', false));
        self::assertSame([], $resolver->lookups);
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public function addresses(): array
    {
        return [
            '10/8' => ['10.1.2.3', true],
            '172.16/12' => ['172.20.0.1', true],
            '192.168/16' => ['192.168.1.1', true],
            'loopback' => ['127.0.0.1', true],
            'link local' => ['169.254.169.254', true],
            'zero' => ['0.0.0.0', true],
            'ipv6 loopback' => ['::1', true],
            'ipv6 unique local' => ['fd00::1', true],
            'public' => ['93.184.216.34', false],
            'public ipv6' => ['2606:4700::1111', false],
        ];
    }

    /**
     * @dataProvider addresses
     */
    public function testClassifiesAddresses(string $ip, bool $private): void
    {
        self::assertSame($private, TrackingDomainPolicy::isPrivateOrReservedIp($ip));
    }

    private static function resolver(): FakeHostResolver
    {
        return new FakeHostResolver([
            'nowhere.example-shop.com' => [],
            'internal.example-shop.com' => ['10.0.0.7'],
            'loop.example-shop.com' => ['127.0.0.1'],
            'mixed.example-shop.com' => ['93.184.216.34', '192.168.0.10'],
        ]);
    }
}
