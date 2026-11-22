<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Adapter;

/**
 * Raw storage of the storefront outbox in the OpenCart session (`session->data['axitrace_outbox']`).
 * The core owns the item format, the cap and the drain; the adapter only reads and writes the list.
 */
interface SessionOutboxInterface
{
    /**
     * @return list<array<string, mixed>>
     */
    public function load(): array;

    /**
     * @param list<array<string, mixed>> $items
     */
    public function save(array $items): void;
}
