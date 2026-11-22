<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Support;

use Axitrace\OpenCart\Core\Adapter\ConfigStoreInterface;

final class InMemoryConfigStore implements ConfigStoreInterface
{
    /** @var array<int, array<string, string>> store id => key => value */
    public array $settings = [];

    /** @var array<int, array<string, string|int|float|bool|array<array-key, mixed>|null>> */
    public array $core = [];

    /**
     * @param array<int, array<string, string>> $settings
     */
    public function __construct(array $settings = [])
    {
        $this->settings = $settings;
    }

    public function get(string $key, int $storeId): ?string
    {
        return $this->settings[$storeId][$key] ?? null;
    }

    public function replaceAll(array $values, int $storeId): void
    {
        $this->settings[$storeId] = $values;
    }

    public function deleteAll(int $storeId): void
    {
        unset($this->settings[$storeId]);
    }

    public function core(string $key, int $storeId)
    {
        return $this->core[$storeId][$key] ?? null;
    }

    public function storeIds(): array
    {
        $ids = array_keys($this->settings + $this->core + [0 => []]);
        sort($ids);

        return $ids;
    }
}
