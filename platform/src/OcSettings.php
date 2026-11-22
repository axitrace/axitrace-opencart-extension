<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Platform;

use Axitrace\OpenCart\Core\Adapter\ConfigStoreInterface;
use Axitrace\OpenCart\Core\Adapter\DbGatewayInterface;
use Axitrace\OpenCart\Core\Config\ExtensionConfig;

/**
 * ConfigStoreInterface on OpenCart's `setting` table, which has the same shape on both branches
 * (store_id, code, key, value, serialized). Writes mirror model_setting_setting->editSetting().
 */
final class OcSettings implements ConfigStoreInterface
{
    private DbGatewayInterface $db;

    /** @var array<int, array<string, array{value: string, serialized: bool}>> */
    private array $cache = [];

    public function __construct(DbGatewayInterface $db)
    {
        $this->db = $db;
    }

    public function get(string $key, int $storeId): ?string
    {
        $row = $this->row($key, $storeId);
        if ($row === null) {
            return null;
        }

        return $row['serialized'] ? (string) json_encode(json_decode($row['value'], true)) : $row['value'];
    }

    public function replaceAll(array $values, int $storeId): void
    {
        $this->deleteAll($storeId);
        foreach ($values as $key => $value) {
            if (strpos($key, ExtensionConfig::CODE . '_') !== 0) {
                continue;
            }
            $this->db->execute(sprintf(
                "INSERT INTO `%ssetting` SET `store_id` = %d, `code` = '%s', `key` = '%s', `value` = '%s', `serialized` = 0",
                $this->db->prefix(),
                $storeId,
                ExtensionConfig::CODE,
                $this->db->escape($key),
                $this->db->escape($value)
            ));
        }
        unset($this->cache[$storeId]);
    }

    public function deleteAll(int $storeId): void
    {
        $this->db->execute(sprintf(
            "DELETE FROM `%ssetting` WHERE `store_id` = %d AND `code` = '%s'",
            $this->db->prefix(),
            $storeId,
            ExtensionConfig::CODE
        ));
        unset($this->cache[$storeId]);
    }

    public function core(string $key, int $storeId)
    {
        $row = $this->row($key, $storeId);
        if ($row === null) {
            return null;
        }
        if (!$row['serialized']) {
            return $row['value'];
        }
        $decoded = json_decode($row['value'], true);

        return is_array($decoded) || is_scalar($decoded) ? $decoded : null;
    }

    public function storeIds(): array
    {
        $ids = [0];
        foreach ($this->db->select(sprintf('SELECT `store_id` FROM `%sstore` ORDER BY `store_id`', $this->db->prefix())) as $row) {
            $id = (int) $row['store_id'];
            if (!in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * @return array{value: string, serialized: bool}|null
     */
    private function row(string $key, int $storeId): ?array
    {
        if (!isset($this->cache[$storeId])) {
            $this->cache[$storeId] = [];
            foreach ($this->db->select(sprintf(
                "SELECT `key`, `value`, `serialized` FROM `%ssetting` WHERE `store_id` = %d AND (`code` = '%s' OR `code` = 'config')",
                $this->db->prefix(),
                $storeId,
                ExtensionConfig::CODE
            )) as $row) {
                $this->cache[$storeId][(string) $row['key']] = ['value' => (string) $row['value'], 'serialized' => (string) $row['serialized'] === '1'];
            }
        }
        if (isset($this->cache[$storeId][$key])) {
            return $this->cache[$storeId][$key];
        }
        if (strpos($key, 'config_') === 0) {
            return null;
        }
        // A key of another code (for example payment_cod_order_status_id).
        $rows = $this->db->select(sprintf(
            "SELECT `value`, `serialized` FROM `%ssetting` WHERE `store_id` = %d AND `key` = '%s' LIMIT 1",
            $this->db->prefix(),
            $storeId,
            $this->db->escape($key)
        ));

        return isset($rows[0]) ? ['value' => (string) $rows[0]['value'], 'serialized' => (string) $rows[0]['serialized'] === '1'] : null;
    }
}
