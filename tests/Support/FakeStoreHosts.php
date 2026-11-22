<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Support;

use Axitrace\OpenCart\Core\Adapter\StoreHostsReaderInterface;
use Axitrace\OpenCart\Core\Domain\StoreHosts;

final class FakeStoreHosts implements StoreHostsReaderInterface
{
    /** @var list<StoreHosts> */
    public array $stores;

    /**
     * @param list<StoreHosts> $stores
     */
    public function __construct(array $stores)
    {
        $this->stores = $stores;
    }

    public function stores(): array
    {
        return $this->stores;
    }
}
