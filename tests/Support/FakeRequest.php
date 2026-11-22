<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Support;

use Axitrace\OpenCart\Core\Adapter\RequestContextInterface;

final class FakeRequest implements RequestContextInterface
{
    /** @var array<string, string> */
    public array $cookies;

    /** @var array<string, mixed> */
    public array $query;

    public string $ip;

    public string $userAgent;

    public string $url;

    /**
     * @param array<string, string> $cookies
     * @param array<string, mixed>  $query
     */
    public function __construct(array $cookies = [], array $query = [], string $ip = '203.0.113.7', string $userAgent = 'Mozilla/5.0 Test', string $url = 'https://shop.example.com/index.php')
    {
        $this->cookies = $cookies;
        $this->query = $query;
        $this->ip = $ip;
        $this->userAgent = $userAgent;
        $this->url = $url;
    }

    public function cookies(): array { return $this->cookies; }
    public function query(): array { return $this->query; }
    public function clientIp(): string { return $this->ip; }
    public function userAgent(): string { return $this->userAgent; }
    public function url(): string { return $this->url; }
}
