<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Storefront;

use Axitrace\OpenCart\Core\Config\ExtensionConfig;
use Axitrace\OpenCart\Core\Exclusion\CustomerGroupExclusion;

/**
 * The uncached status endpoint (`index.php?route=extension/axitrace/status`): may the SDK start for
 * the current visitor, and which outbox events are waiting. `{"tracked": bool, "events": [...]}`,
 * never the customer group or anything else about the customer. An excluded customer's outbox is
 * emptied without being sent.
 */
final class StatusResponder
{
    public const HEADERS = [
        'Content-Type' => 'application/json; charset=utf-8',
        'Cache-Control' => 'no-store, private, max-age=0',
        'Pragma' => 'no-cache',
        'X-Content-Type-Options' => 'nosniff',
        'X-Robots-Tag' => 'noindex, nofollow',
    ];

    private ExtensionConfig $config;

    private CustomerGroupExclusion $exclusion;

    public function __construct(ExtensionConfig $config, CustomerGroupExclusion $exclusion)
    {
        $this->config = $config;
        $this->exclusion = $exclusion;
    }

    /**
     * @param int|null $customerGroupId the logged-in customer's group, null for a guest
     *
     * @return array{tracked: bool, events: list<array{event: string, eventSalt: string, data: array<string, mixed>}>}
     */
    public function respond(int $storeId, ?int $customerGroupId, Outbox $outbox): array
    {
        $tracked = $this->config->isEnabled($storeId) && !$this->exclusion->excludes($customerGroupId, $storeId);
        $events = $outbox->drain();

        return ['tracked' => $tracked, 'events' => $tracked ? $events : []];
    }

    /**
     * The encoded answer. The outbox is emptied only after the body was built and encoded, so an
     * event that cannot be encoded stays for the next request instead of being lost.
     */
    public function body(int $storeId, ?int $customerGroupId, Outbox $outbox): string
    {
        $tracked = $this->config->isEnabled($storeId) && !$this->exclusion->excludes($customerGroupId, $storeId);
        $body = StorefrontJson::encode(['tracked' => $tracked, 'events' => $tracked ? $outbox->peek() : []]);
        $outbox->drain();

        return $body;
    }

    /** What the route answers when the status cannot be computed: no events, no "tracked" claim. */
    public const FALLBACK_BODY = '{"events":[]}';
}
