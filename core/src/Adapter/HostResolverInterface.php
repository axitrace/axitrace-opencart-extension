<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Adapter;

interface HostResolverInterface
{
    /**
     * IPv4 addresses of the host; an empty list when it does not resolve.
     *
     * @return list<string>
     */
    public function resolve(string $host): array;
}
