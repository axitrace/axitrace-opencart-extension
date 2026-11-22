<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Platform;

use Axitrace\OpenCart\Core\Adapter\SessionOutboxInterface;

/** SessionOutboxInterface on `session->data['axitrace_outbox']`. */
final class OcSession implements SessionOutboxInterface
{
    public const KEY = 'axitrace_outbox';

    /** @var object */
    private $session;

    /**
     * @param object $session OpenCart's `session` registry object
     */
    public function __construct($session)
    {
        $this->session = $session;
    }

    public function load(): array
    {
        $items = $this->session->data[self::KEY] ?? [];
        if (!is_array($items)) {
            return [];
        }
        $list = [];
        foreach ($items as $item) {
            if (is_array($item)) {
                $clean = [];
                foreach ($item as $key => $value) {
                    $clean[(string) $key] = $value;
                }
                $list[] = $clean;
            }
        }

        return $list;
    }

    public function save(array $items): void
    {
        if ($items === []) {
            unset($this->session->data[self::KEY]);

            return;
        }
        $this->session->data[self::KEY] = $items;
    }
}
