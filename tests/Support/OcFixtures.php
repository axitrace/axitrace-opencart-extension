<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Support;

use Axitrace\OpenCart\Core\Purchase\OrderData;
use Axitrace\OpenCart\Core\Purchase\OrderRowMapper;

/**
 * The orders captured by T1 on the local OpenCart matrix (tests/fixtures/oc/<tag>/<step>.json),
 * mapped exactly as the adapters map their query results.
 */
final class OcFixtures
{
    public const FULL_TIER = ['3.0.3.8', '4.1.0.4'];
    public const ALL_TAGS = ['3.0.3.8', '3.0.5.1', '4.0.2.3', '4.1.0.4'];

    /** product_option_value_id => option_value_id of sample product 42 (T1 item 6 f). */
    public const PRODUCT_42_OPTIONS = [3 => 40, 6 => 31];

    /**
     * @return array<string, mixed>
     */
    public static function step(string $tag, string $step): array
    {
        $path = __DIR__ . '/../fixtures/oc/' . $tag . '/' . $step . '.json';
        $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new \RuntimeException('Unreadable fixture ' . $path);
        }

        return $decoded;
    }

    public static function order(string $tag, string $step, string $timezone = 'UTC', int $orderIndex = 0): OrderData
    {
        $rows = self::step($tag, $step)['order_after_step'];
        $order = $rows['order'][$orderIndex];

        return (new OrderRowMapper())->map(
            $order,
            array_values(array_filter($rows['order_product'], static function (array $row) use ($order): bool {
                return $row['order_id'] === $order['order_id'];
            })),
            array_values(array_filter($rows['order_option'], static function (array $row) use ($order): bool {
                return $row['order_id'] === $order['order_id'];
            })),
            array_values(array_filter($rows['order_total'], static function (array $row) use ($order): bool {
                return $row['order_id'] === $order['order_id'];
            })),
            self::PRODUCT_42_OPTIONS,
            $timezone,
            [222 => 'GB'],
            [3563 => 'LAN']
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function events(string $tag, string $step, string $triggerContains): array
    {
        $events = [];
        foreach (self::step($tag, $step)['events'] as $event) {
            if (strpos((string) $event['trigger'], $triggerContains) !== false) {
                $events[] = $event;
            }
        }

        return $events;
    }
}
