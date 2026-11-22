<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Adapter;

/**
 * OpenCart settings of one store (`setting` table, column `store_id`; 0 = the default store).
 *
 * The extension's own keys are all prefixed `analytics_axitrace_` (OpenCart's header loads an
 * analytics extension only when `analytics_<code>_status` is set). They hold plain strings: the
 * core encodes lists as comma-separated values itself, so the OpenCart 3 and OpenCart 4 encodings of
 * serialized settings never matter.
 *
 * Runtime state (tokens, locks, failures) never goes here: OpenCart's editSetting() deletes every
 * key of the code on each save. It lives in the `axitrace_state` table ({@see \Axitrace\OpenCart\Core\Install\StateStore}).
 */
interface ConfigStoreInterface
{
    /** The stored value of one extension key, or null when the key was never saved for the store. */
    public function get(string $key, int $storeId): ?string;

    /**
     * Replaces every `analytics_axitrace_*` key of the store with the given values (editSetting()).
     *
     * @param array<string, string> $values full key names
     */
    public function replaceAll(array $values, int $storeId): void;

    /** Deletes every `analytics_axitrace_*` key of the store (deleteSetting()). */
    public function deleteAll(int $storeId): void;

    /**
     * One of OpenCart's own settings of the store (for example `config_processing_status`), with
     * serialized values already decoded; null when unset.
     *
     * @return string|int|float|bool|array<array-key, mixed>|null
     */
    public function core(string $key, int $storeId);

    /**
     * Ids of every store of the shop, the default store 0 included.
     *
     * @return list<int>
     */
    public function storeIds(): array;
}
