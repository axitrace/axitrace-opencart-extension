<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Support;

use Axitrace\OpenCart\Core\Adapter\HostResolverInterface;

final class FakeHostResolver implements HostResolverInterface
{
    /** @var array<string, list<string>> */
    private array $hosts;

    /** @var list<string> */
    public array $lookups = [];

    /**
     * @param array<string, list<string>> $hosts unknown hosts resolve to a public address
     */
    public function __construct(array $hosts = [])
    {
        $this->hosts = $hosts;
    }

    public function resolve(string $host): array
    {
        $this->lookups[] = $host;

        return $this->hosts[$host] ?? ['93.184.216.34'];
    }
}
