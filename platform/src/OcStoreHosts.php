<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Platform;

use Axitrace\OpenCart\Core\Adapter\DbGatewayInterface;
use Axitrace\OpenCart\Core\Adapter\StoreHostsReaderInterface;
use Axitrace\OpenCart\Core\Domain\StoreHosts;

/** Store 0 from the catalog URL constants, the other stores from the `store` table (url, ssl). */
final class OcStoreHosts implements StoreHostsReaderInterface
{
    private DbGatewayInterface $db;

    /** @var list<string> */
    private array $defaultUrls;

    /**
     * @param list<string> $defaultUrls store 0's catalog URLs (HTTP_SERVER / HTTPS_SERVER, HTTP_CATALOG in the admin)
     */
    public function __construct(DbGatewayInterface $db, array $defaultUrls)
    {
        $this->db = $db;
        $this->defaultUrls = $defaultUrls;
    }

    public function stores(): array
    {
        $stores = [StoreHosts::fromUrls(0, $this->defaultUrls)];
        foreach ($this->db->select(sprintf('SELECT * FROM `%sstore` ORDER BY `store_id`', $this->db->prefix())) as $row) {
            $urls = [(string) ($row['url'] ?? '')];
            if (isset($row['ssl']) && (string) $row['ssl'] !== '') {
                $urls[] = (string) $row['ssl'];
            }
            $stores[] = StoreHosts::fromUrls((int) $row['store_id'], $urls);
        }

        return $stores;
    }

    public function store(int $storeId): StoreHosts
    {
        foreach ($this->stores() as $store) {
            if ($store->storeId() === $storeId) {
                return $store;
            }
        }

        return new StoreHosts($storeId, []);
    }
}
