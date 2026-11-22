<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Exclusion;

use Axitrace\OpenCart\Core\Config\ExtensionConfig;

/**
 * "Customer groups excluded from tracking" (B2B): server side on the order's `customer_group_id`,
 * on the storefront through the uncached status endpoint for the session customer's group.
 */
final class CustomerGroupExclusion
{
    private ExtensionConfig $config;

    public function __construct(ExtensionConfig $config)
    {
        $this->config = $config;
    }

    public function isConfigured(int $storeId): bool
    {
        return $this->config->excludedCustomerGroupIds($storeId) !== [];
    }

    /**
     * @param int|null $customerGroupId null for a guest on the storefront: a visitor who is not
     *                                  logged in is never excluded (they cannot be recognised)
     */
    public function excludes(?int $customerGroupId, int $storeId): bool
    {
        if ($customerGroupId === null || $customerGroupId <= 0) {
            return false;
        }

        return in_array($customerGroupId, $this->config->excludedCustomerGroupIds($storeId), true);
    }
}
