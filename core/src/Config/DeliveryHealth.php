<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Config;

use Axitrace\OpenCart\Core\Adapter\ClockInterface;
use Axitrace\OpenCart\Core\Install\StateStore;

/**
 * What the health panel shows about deliveries of one store: the time of the last accepted
 * delivery (`last_success_at`) and whether AxiTrace accepted the secret key for costs
 * (`cost_key_state`, from the x-axitrace-cost-key response header).
 */
final class DeliveryHealth
{
    /** The request carried the secret key and AxiTrace kept the costs. */
    public const COST_KEY_ACCEPTED = 'accepted';

    /** The request carried a key AxiTrace does not recognise: accepted, costs dropped. */
    public const COST_KEY_UNVERIFIED = 'unverified';

    /** No secret key configured: purchases are sent without costs. */
    public const COST_KEY_NONE = 'none';

    private StateStore $state;

    private ClockInterface $clock;

    public function __construct(StateStore $state, ClockInterface $clock)
    {
        $this->state = $state;
        $this->clock = $clock;
    }

    public function recordSuccess(int $storeId, bool $withSecretKey, ?string $costKeyHeader): void
    {
        $this->state->set(StateStore::LAST_SUCCESS_AT, $this->clock->now()->format(DATE_ATOM), $storeId);

        if (!$withSecretKey) {
            $state = self::COST_KEY_NONE;
        } elseif (strtolower(trim((string) $costKeyHeader)) === self::COST_KEY_UNVERIFIED) {
            $state = self::COST_KEY_UNVERIFIED;
        } else {
            $state = self::COST_KEY_ACCEPTED;
        }
        if ($this->costKeyState($storeId) !== $state) {
            $this->state->set(StateStore::COST_KEY_STATE, $state, $storeId);
        }
    }

    public function lastSuccess(int $storeId): string
    {
        return (string) $this->state->get(StateStore::LAST_SUCCESS_AT, $storeId);
    }

    public function costKeyState(int $storeId): string
    {
        return (string) $this->state->get(StateStore::COST_KEY_STATE, $storeId);
    }
}
