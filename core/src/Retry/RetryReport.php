<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Retry;

/** Counts of one retry run, printed by the cron route and "Retry now". */
final class RetryReport
{
    private int $processed;
    private int $delivered;
    private int $failed;
    private int $dead;
    private int $parked;
    private bool $budgetExhausted;

    public function __construct(int $processed = 0, int $delivered = 0, int $failed = 0, int $dead = 0, int $parked = 0, bool $budgetExhausted = false)
    {
        $this->processed = $processed;
        $this->delivered = $delivered;
        $this->failed = $failed;
        $this->dead = $dead;
        $this->parked = $parked;
        $this->budgetExhausted = $budgetExhausted;
    }

    public function processed(): int { return $this->processed; }
    public function delivered(): int { return $this->delivered; }
    public function failed(): int { return $this->failed; }
    public function dead(): int { return $this->dead; }
    public function parked(): int { return $this->parked; }
    public function budgetExhausted(): bool { return $this->budgetExhausted; }

    public function summary(): string
    {
        return sprintf(
            'processed=%d delivered=%d failed=%d dead=%d parked=%d%s',
            $this->processed,
            $this->delivered,
            $this->failed,
            $this->dead,
            $this->parked,
            $this->budgetExhausted ? ' budget_exhausted=1' : ''
        );
    }
}
