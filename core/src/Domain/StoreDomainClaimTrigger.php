<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Domain;

use Axitrace\OpenCart\Core\Adapter\ClockInterface;
use Axitrace\OpenCart\Core\Adapter\DeferredTaskSchedulerInterface;
use Axitrace\OpenCart\Core\Install\StateStore;

/**
 * The daily store domain claim without a system cron (A56): an admin, storefront (PHP-FPM only,
 * after the response) or cron request runs {@see StoreDomainClaimer::claimAll()} at its end once
 * `claim_due_at` is reached. A shop that never claimed claims at the first such request.
 */
final class StoreDomainClaimTrigger
{
    private StateStore $state;

    private StoreDomainClaimer $claimer;

    private DeferredTaskSchedulerInterface $scheduler;

    private ClockInterface $clock;

    public function __construct(StateStore $state, StoreDomainClaimer $claimer, DeferredTaskSchedulerInterface $scheduler, ClockInterface $clock)
    {
        $this->state = $state;
        $this->claimer = $claimer;
        $this->scheduler = $scheduler;
        $this->clock = $clock;
    }

    public function maybeSchedule(bool $storefront): bool
    {
        $now = $this->clock->now()->getTimestamp();
        $due = trim((string) $this->state->get(StateStore::CLAIM_DUE_AT));
        if ($due !== '' && ctype_digit($due) && (int) $due > $now) {
            return false;
        }
        if ($storefront && !$this->scheduler->canFinishResponseFirst()) {
            return false;
        }

        // Taken before the claim runs, so requests arriving meanwhile do not claim again.
        $this->state->set(StateStore::CLAIM_DUE_AT, (string) ($now + StoreDomainClaimer::INTERVAL_SECONDS));
        $this->scheduler->defer(function (): void {
            $this->claimer->claimAll();
        });

        return true;
    }

    /** Makes the next ordinary request claim (settings saved, extension upgraded). */
    public function claimSoon(): void
    {
        $this->state->set(StateStore::CLAIM_DUE_AT, '0');
    }
}
