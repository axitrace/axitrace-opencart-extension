<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Install;

use Axitrace\OpenCart\Core\Adapter\ClockInterface;
use Axitrace\OpenCart\Core\Adapter\DeferredTaskSchedulerInterface;
use Axitrace\OpenCart\Core\Config\FailureRecorder;
use Axitrace\OpenCart\Core\Support\ErrorText;

/**
 * The schema upgrade of a new extension version on ordinary requests, so a shop whose admin is
 * never opened still upgrades. A request with nothing to do costs one state read. The upgrade runs
 * after the response when the server can finish it first; a failed attempt is recorded and
 * retried at most every {@see RETRY_SECONDS}; a failure after which the schema is current anyway
 * (another request upgraded it at the same time) is no failure.
 */
final class SchemaUpgrade
{
    public const RETRY_SECONDS = 600;
    public const FAILURE_CODE = 'schema_upgrade';

    private SchemaInstaller $schema;

    private StateStore $state;

    private FailureRecorder $failures;

    private ClockInterface $clock;

    private DeferredTaskSchedulerInterface $scheduler;

    public function __construct(SchemaInstaller $schema, StateStore $state, FailureRecorder $failures, ClockInterface $clock, DeferredTaskSchedulerInterface $scheduler)
    {
        $this->schema = $schema;
        $this->state = $state;
        $this->failures = $failures;
        $this->clock = $clock;
        $this->scheduler = $scheduler;
    }

    /**
     * @return bool true when an upgrade ran or was scheduled for the end of this request
     */
    public function maybeUpgrade(): bool
    {
        if (!$this->schema->needsUpgrade()) {
            return false;
        }
        $failedAt = trim((string) $this->state->get(StateStore::UPGRADE_FAILED_AT));
        if ($failedAt !== '' && ctype_digit($failedAt) && $this->clock->now()->getTimestamp() - (int) $failedAt < self::RETRY_SECONDS) {
            return false;
        }

        if ($this->scheduler->canFinishResponseFirst()) {
            $this->scheduler->defer(function (): void {
                $this->run();
            });
        } else {
            $this->run();
        }

        return true;
    }

    private function run(): void
    {
        try {
            $this->schema->upgrade();
            if ($this->state->get(StateStore::UPGRADE_FAILED_AT) !== null) {
                $this->state->delete(StateStore::UPGRADE_FAILED_AT);
            }
            $this->failures->clearGlobal(self::FAILURE_CODE);
        } catch (\Throwable $e) {
            try {
                if (!$this->schema->needsUpgrade()) {
                    return;
                }
                $this->state->set(StateStore::UPGRADE_FAILED_AT, (string) $this->clock->now()->getTimestamp());
            } catch (\Throwable $stateError) {
                // The state table itself failed: the failure below is still recorded.
            }
            $this->failures->recordGlobal(self::FAILURE_CODE, sprintf(
                'Upgrading the AxiTrace tables to version %d failed (%s: %s); it is tried again in %d minutes. Open the AxiTrace settings page to retry now.',
                SchemaInstaller::SCHEMA_VERSION,
                get_class($e),
                ErrorText::message($e),
                (int) (self::RETRY_SECONDS / 60)
            ), true);
        }
    }
}
