<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Retry;

use Axitrace\OpenCart\Core\Install\StateStore;

/**
 * The cron route (`index.php?route=extension/axitrace/cron&token=...`): a wrong or missing token
 * is 403 (compared with hash_equals()), the right one runs a batch of {@see RetryRunner::CRON_BATCH}
 * rows and answers 200 with a plain-text summary (`processed=N ...`).
 */
final class CronResponder
{
    public const HEADERS = [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, private, max-age=0',
        'X-Robots-Tag' => 'noindex, nofollow',
    ];

    private LazyTrigger $trigger;

    private StateStore $state;

    public function __construct(LazyTrigger $trigger, StateStore $state)
    {
        $this->trigger = $trigger;
        $this->state = $state;
    }

    /**
     * @param mixed $token the `token` query parameter
     */
    public function isAuthorized($token): bool
    {
        $expected = trim((string) $this->state->get(StateStore::CRON_TOKEN));

        return $expected !== '' && is_string($token) && hash_equals($expected, $token);
    }

    /**
     * @param mixed $token
     *
     * @return array{status: int, body: string}
     */
    public function respond($token): array
    {
        if (!$this->isAuthorized($token)) {
            return ['status' => 403, 'body' => "Forbidden\n"];
        }

        $report = $this->trigger->runLocked(RetryRunner::CRON_BATCH, RetryRunner::CRON_BUDGET_SECONDS);
        if ($report === null) {
            return ['status' => 200, 'body' => "processed=0 locked=1\n"];
        }

        return ['status' => 200, 'body' => $report->summary() . "\n"];
    }
}
