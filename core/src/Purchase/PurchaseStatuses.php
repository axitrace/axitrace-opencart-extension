<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Purchase;

use Axitrace\OpenCart\Core\Adapter\ConfigStoreInterface;
use Axitrace\OpenCart\Core\Config\ExtensionConfig;

/**
 * The status lists of one store as the state machine uses them: the merchant's purchase statuses
 * or OpenCart's `config_processing_status` + `config_complete_status` read live (D8), never a
 * refund or cancel status.
 */
final class PurchaseStatuses
{
    private ExtensionConfig $config;

    private ConfigStoreInterface $store;

    public function __construct(ExtensionConfig $config, ConfigStoreInterface $store)
    {
        $this->config = $config;
        $this->store = $store;
    }

    /**
     * @return list<int>
     */
    public function purchase(int $storeId): array
    {
        return PurchaseEligibility::effectivePurchaseStatuses(
            $this->config->purchaseStatusIds($storeId),
            $this->core('config_processing_status', $storeId),
            $this->core('config_complete_status', $storeId),
            $this->config->refundStatusIds($storeId),
            $this->config->cancelStatusIds($storeId)
        );
    }

    /**
     * OpenCart's own list of the store, the default store's when the store has none.
     *
     * @return list<int>
     */
    public function core(string $key, int $storeId): array
    {
        $value = $this->store->core($key, $storeId);
        if (($value === null || $value === '' || $value === []) && $storeId !== 0) {
            $value = $this->store->core($key, 0);
        }
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : explode(',', $value);
        }
        if (!is_array($value)) {
            return [];
        }

        $ids = [];
        foreach ($value as $id) {
            if (is_int($id) || (is_string($id) && ctype_digit(trim($id)))) {
                $id = (int) $id;
                if ($id > 0) {
                    $ids[] = $id;
                }
            }
        }

        return array_values(array_unique($ids));
    }
}
