<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Platform;

use Axitrace\OpenCart\Core\Adapter\SessionOutboxInterface;
use Axitrace\OpenCart\Core\Storefront\CartChanges;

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

    /**
     * Reads the session again and puts only our own changes on it. OpenCart loads the whole session
     * at the start of a request and writes the whole of it at the end, without a lock: a status poll
     * that ran next to a login or a checkout step would write back the session from before that step.
     *
     * @param list<string> $handedOut   the `eventSalt` of every item this request took out of the outbox
     * @param mixed        $cartAtStart the cart snapshot the session held when this request began
     */
    public function keepWhatOthersWrote(array $handedOut, $cartAtStart): void
    {
        $own = $this->session->data;
        $waiting = $this->load();
        $this->session->start($this->session->getId());
        if (!is_array($this->session->data) || $this->session->data === []) {
            $this->session->data = $own; // not stored yet: a new session

            return;
        }
        // A snapshot another request changed meanwhile is newer than ours.
        if (isset($own[CartChanges::SESSION_KEY]) && ($this->session->data[CartChanges::SESSION_KEY] ?? null) == $cartAtStart) {
            $this->session->data[CartChanges::SESSION_KEY] = $own[CartChanges::SESSION_KEY];
        }
        $known = array_merge($handedOut, array_column($waiting, 'eventSalt'));
        foreach ($this->load() as $item) {
            if (!in_array($item['eventSalt'] ?? null, $known, true)) {
                $waiting[] = $item;
            }
        }
        $this->save($waiting);
    }
}
