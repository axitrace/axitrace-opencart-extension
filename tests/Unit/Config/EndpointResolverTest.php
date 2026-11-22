<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Unit\Config;

use Axitrace\OpenCart\Core\Adapter\NativeEnvironment;
use Axitrace\OpenCart\Core\Config\EndpointResolver;
use Axitrace\OpenCart\Core\Config\TrackingDomainPolicy;
use Axitrace\OpenCart\Tests\Support\FakeEnvironment;
use Axitrace\OpenCart\Tests\Support\FakeHostResolver;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Axitrace\OpenCart\Core\Config\EndpointResolver
 * @covers \Axitrace\OpenCart\Core\Config\ResolvedEndpoints
 */
final class EndpointResolverTest extends TestCase
{
    private const OVERRIDES = [
        'AXITRACE_DEV_API_BASE_URL' => 'http://axi-e2e-oc-ingestion:8080/',
        'AXITRACE_DEV_SDK_BASE_URL' => 'http://localhost:8188',
        'AXITRACE_DEV_ADMIN_BASE_URL' => 'http://axi-e2e-oc-admin:8000',
    ];

    public function testDefaultDomain(): void
    {
        $endpoints = self::resolver()->resolve('');

        self::assertSame('https://stat.axitrace.com', $endpoints->apiBaseUrl());
        self::assertSame('https://stat.axitrace.com', $endpoints->sdkBaseUrl());
        self::assertSame('https://axitrace.com', $endpoints->claimBaseUrl());
        self::assertNull($endpoints->error());
        self::assertFalse($endpoints->overrideActive());
    }

    public function testCustomTrackingDomain(): void
    {
        $endpoints = self::resolver()->resolve('Track.Example-Shop.com');

        self::assertSame('https://track.example-shop.com', $endpoints->apiBaseUrl());
        self::assertSame('https://track.example-shop.com', $endpoints->sdkBaseUrl());
        self::assertSame('https://axitrace.com', $endpoints->claimBaseUrl());
    }

    public function testARefusedDomainFallsBackAndReportsWhy(): void
    {
        $endpoints = self::resolver()->resolve('internal.example-shop.com');

        self::assertSame('https://stat.axitrace.com', $endpoints->apiBaseUrl());
        self::assertSame(TrackingDomainPolicy::ERROR_PRIVATE_ADDRESS, $endpoints->error());
        self::assertSame('internal.example-shop.com', $endpoints->rejectedDomain());
    }

    public function testBrowserUrlsSkipTheDnsLookup(): void
    {
        $hosts = new FakeHostResolver(['internal.example-shop.com' => ['10.0.0.7']]);
        $resolver = new EndpointResolver(new FakeEnvironment(), new TrackingDomainPolicy($hosts));

        self::assertSame('https://internal.example-shop.com', $resolver->resolve('internal.example-shop.com', false)->sdkBaseUrl());
        self::assertSame([], $hosts->lookups);
    }

    public function testOverrideIsIgnoredWithoutTheDevConstant(): void
    {
        $endpoints = self::resolver(new FakeEnvironment(false, self::OVERRIDES))->resolve('stat.axitrace.com');

        self::assertSame('https://stat.axitrace.com', $endpoints->apiBaseUrl());
        self::assertSame('https://stat.axitrace.com', $endpoints->sdkBaseUrl());
        self::assertSame('https://axitrace.com', $endpoints->claimBaseUrl());
        self::assertFalse($endpoints->overrideActive());
    }

    public function testOverrideIsHonouredWithTheDevConstantAndTheEnvironment(): void
    {
        $endpoints = self::resolver(new FakeEnvironment(true, self::OVERRIDES))->resolve('stat.axitrace.com');

        self::assertSame('http://axi-e2e-oc-ingestion:8080', $endpoints->apiBaseUrl());
        self::assertSame('http://localhost:8188', $endpoints->sdkBaseUrl());
        self::assertSame('http://axi-e2e-oc-admin:8000', $endpoints->claimBaseUrl());
        self::assertTrue($endpoints->overrideActive());
    }

    public function testTheDevConstantAloneChangesNothing(): void
    {
        $endpoints = self::resolver(new FakeEnvironment(true))->resolve('stat.axitrace.com');

        self::assertSame('https://stat.axitrace.com', $endpoints->apiBaseUrl());
        self::assertFalse($endpoints->overrideActive());
    }

    public function testAPartialOverrideKeepsTheOtherBases(): void
    {
        $endpoints = self::resolver(new FakeEnvironment(true, ['AXITRACE_DEV_SDK_BASE_URL' => 'http://localhost:8188']))
            ->resolve('track.example-shop.com');

        self::assertSame('https://track.example-shop.com', $endpoints->apiBaseUrl());
        self::assertSame('http://localhost:8188', $endpoints->sdkBaseUrl());
        self::assertSame('https://axitrace.com', $endpoints->claimBaseUrl());
        self::assertTrue($endpoints->overrideActive());
    }

    public function testAnOverrideThatIsNotAnHttpUrlIsIgnored(): void
    {
        $endpoints = self::resolver(new FakeEnvironment(true, ['AXITRACE_DEV_SDK_BASE_URL' => 'javascript:alert(1)']))
            ->resolve('stat.axitrace.com');

        self::assertSame('https://stat.axitrace.com', $endpoints->sdkBaseUrl());
        self::assertFalse($endpoints->overrideActive());
    }

    public function testTheNativeEnvironmentNeedsTheBooleanConstant(): void
    {
        self::assertFalse(defined('AXITRACE_DEV_MODE'));
        self::assertFalse((new NativeEnvironment())->isDevMode());
    }

    private static function resolver(?FakeEnvironment $environment = null): EndpointResolver
    {
        return new EndpointResolver(
            $environment ?? new FakeEnvironment(),
            new TrackingDomainPolicy(new FakeHostResolver(['internal.example-shop.com' => ['10.0.0.7']]))
        );
    }
}
