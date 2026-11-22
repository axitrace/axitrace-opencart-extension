<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Storefront;

use Axitrace\OpenCart\Core\Adapter\SecureRandomInterface;
use Axitrace\OpenCart\Core\Adapter\SessionOutboxInterface;

/**
 * The session outbox (A3): core controller events push storefront events here, the uncached
 * status endpoint hands them to the browser once and empties the list. Each item carries a
 * server-generated `eventSalt` (UUID v4; the browser purchase brings its own GA4 id), so a re-poll
 * or a second tab never sends an event twice. At most {@see MAX_ITEMS}: the oldest are dropped.
 */
final class Outbox
{
    public const MAX_ITEMS = 20;

    private SessionOutboxInterface $storage;

    private SecureRandomInterface $random;

    public function __construct(SessionOutboxInterface $session, SecureRandomInterface $random)
    {
        $this->storage = $session;
        $this->random = $random;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function push(string $event, array $data, ?string $eventSalt = null): void
    {
        $items = $this->items();
        $items[] = ['event' => $event, 'eventSalt' => $eventSalt ?? $this->uuidV4(), 'data' => $data];
        if (count($items) > self::MAX_ITEMS) {
            $items = array_slice($items, -self::MAX_ITEMS);
        }
        $this->storage->save($items);
    }

    /**
     * Every pending item, left in the outbox.
     *
     * @return list<array{event: string, eventSalt: string, data: array<string, mixed>}>
     */
    public function peek(): array
    {
        return $this->items();
    }

    /**
     * Returns every pending item and empties the outbox.
     *
     * @return list<array{event: string, eventSalt: string, data: array<string, mixed>}>
     */
    public function drain(): array
    {
        $items = $this->items();
        if ($items !== []) {
            $this->storage->save([]);
        }

        return $items;
    }

    /**
     * @return list<array{event: string, eventSalt: string, data: array<string, mixed>}>
     */
    private function items(): array
    {
        $items = [];
        foreach ($this->storage->load() as $item) {
            if (isset($item['event'], $item['eventSalt'], $item['data']) && is_string($item['event']) && is_string($item['eventSalt']) && is_array($item['data'])) {
                $data = [];
                foreach ($item['data'] as $key => $value) {
                    $data[(string) $key] = $value;
                }
                $items[] = ['event' => $item['event'], 'eventSalt' => $item['eventSalt'], 'data' => $data];
            }
        }

        return $items;
    }

    private function uuidV4(): string
    {
        $hex = bin2hex($this->random->bytes(16));
        $timeHi = (hexdec(substr($hex, 12, 4)) & 0x0FFF) | 0x4000;
        $clockSeq = (hexdec(substr($hex, 16, 4)) & 0x3FFF) | 0x8000;

        return sprintf('%s-%s-%04x-%04x-%s', substr($hex, 0, 8), substr($hex, 8, 4), $timeHi, $clockSeq, substr($hex, 20, 12));
    }
}
