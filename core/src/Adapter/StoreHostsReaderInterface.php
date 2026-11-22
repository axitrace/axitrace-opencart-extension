<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Adapter;

use Axitrace\OpenCart\Core\Domain\StoreHosts;

interface StoreHostsReaderInterface
{
    /**
     * Every store of the shop with its storefront hosts (store 0 from HTTP_SERVER / HTTPS_SERVER,
     * the others from the `store` table).
     *
     * @return list<StoreHosts>
     */
    public function stores(): array;
}
