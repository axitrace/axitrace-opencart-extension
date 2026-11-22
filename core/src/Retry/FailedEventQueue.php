<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Retry;

use Axitrace\OpenCart\Core\Adapter\DbGatewayInterface;
use Axitrace\OpenCart\Core\Install\StateStore;
use Axitrace\OpenCart\Core\Support\Time;

/**
 * Table `axitrace_failed_event`: deliveries that did not reach AxiTrace (T9).
 *
 * A row holds the request body exactly as built (same event id, so a resend deduplicates), the
 * endpoint and the store it belongs to - never the secret key, which is read again from that
 * store's settings at every attempt.
 *
 * Schedule: a new row waits 5 minutes; every further failure doubles the wait, capped at 6 hours:
 * min(5 min x 2^(n-1), 6 h) after the n-th failed attempt. After {@see MAX_ATTEMPTS} attempts, or at
 * once for a request AxiTrace refused (400, 413, 415, unknown public key), the row is `dead`: kept
 * {@see DEAD_RETENTION_DAYS} days for the delivery log, then pruned. A delivered row is deleted.
 *
 * A refund AxiTrace refused because of the secret key is `parked`: never retried on its own,
 * listed in the delivery log, and queued again by "Retry now" once the merchant entered a valid key.
 *
 * `retry_due_at` (shop-wide state, Unix time) holds the earliest due row, so the lazy trigger can
 * decide without a query whether anything is due.
 */
final class FailedEventQueue
{
    public const ENDPOINT_PIXEL = 'pixel';
    public const ENDPOINT_REFUND = 'refund';

    public const STATUS_QUEUED = 'queued';
    public const STATUS_DEAD = 'dead';
    public const STATUS_PARKED = 'parked';

    public const MAX_ATTEMPTS = 10;
    public const BASE_DELAY_SECONDS = 300;
    public const MAX_DELAY_SECONDS = 21600;
    public const DEAD_RETENTION_DAYS = 30;

    private const MAX_ERROR_LENGTH = 512;

    private DbGatewayInterface $db;

    private StateStore $state;

    public function __construct(DbGatewayInterface $db, StateStore $state)
    {
        $this->db = $db;
        $this->state = $state;
    }

    /** Wait after the n-th failed attempt (n >= 1): min(5 min x 2^(n-1), 6 h). */
    public static function backoffSeconds(int $failedAttempts): int
    {
        $n = max(1, $failedAttempts);
        if ($n > 12) {
            return self::MAX_DELAY_SECONDS;
        }

        return min(self::BASE_DELAY_SECONDS * (2 ** ($n - 1)), self::MAX_DELAY_SECONDS);
    }

    /**
     * Queues a request whose first attempt failed; a request already queued under the same event
     * id and endpoint is not queued twice.
     *
     * @param array<string, mixed> $payload
     */
    public function enqueue(string $eventId, string $endpoint, int $storeId, array $payload, string $error, \DateTimeImmutable $now): void
    {
        if ($this->isQueued($eventId, $endpoint)) {
            return;
        }

        $next = $now->modify(sprintf('+%d seconds', self::backoffSeconds(1)));
        $this->insert($eventId, $endpoint, $storeId, $payload, 1, $next, $error, self::STATUS_QUEUED, $now);
        $this->markDueBy($next);
    }

    /**
     * Records a request AxiTrace refused for good, for the delivery log; never retried.
     *
     * @param array<string, mixed> $payload
     */
    public function addDead(string $eventId, string $endpoint, int $storeId, array $payload, string $error, \DateTimeImmutable $now): void
    {
        $this->insert($eventId, $endpoint, $storeId, $payload, 1, $now, $error, self::STATUS_DEAD, $now);
    }

    /**
     * Parks a refund AxiTrace refused because of the secret key.
     *
     * @param array<string, mixed> $payload
     */
    public function park(string $eventId, string $endpoint, int $storeId, array $payload, string $error, \DateTimeImmutable $now): void
    {
        $this->insert($eventId, $endpoint, $storeId, $payload, 1, $now, $error, self::STATUS_PARKED, $now);
    }

    public function markParked(FailedEvent $event, string $error, \DateTimeImmutable $now): void
    {
        $this->db->update(sprintf(
            "UPDATE `%saxitrace_failed_event` SET `attempts` = %d, `next_attempt_at` = '%s', `last_error` = '%s', `status` = '%s' WHERE `id` = %d",
            $this->db->prefix(),
            $event->attempts() + 1,
            Time::utc($now),
            $this->db->escape(self::bounded($error)),
            self::STATUS_PARKED,
            $event->id()
        ));
    }

    /**
     * Queued rows due now, oldest due first.
     *
     * @return list<FailedEvent>
     */
    public function due(\DateTimeImmutable $now, int $limit): array
    {
        return $this->events(sprintf(
            "SELECT * FROM `%saxitrace_failed_event` WHERE `status` = '%s' AND `next_attempt_at` <= '%s' ORDER BY `next_attempt_at`, `id` LIMIT %d",
            $this->db->prefix(),
            self::STATUS_QUEUED,
            Time::utc($now),
            max(1, $limit)
        ));
    }

    public function delete(int $id): void
    {
        $this->db->update(sprintf('DELETE FROM `%saxitrace_failed_event` WHERE `id` = %d', $this->db->prefix(), $id));
    }

    /** True when one more failed attempt of $event reaches {@see MAX_ATTEMPTS}. */
    public static function diesAtNextFailure(FailedEvent $event): bool
    {
        return $event->attempts() + 1 >= self::MAX_ATTEMPTS;
    }

    /**
     * Counts one more failed attempt of a QUEUED row: reschedules it with the backoff, or marks it
     * dead after {@see MAX_ATTEMPTS}. Returns the rows changed: 0 when the row was deleted or is no
     * longer queued.
     */
    public function recordFailure(FailedEvent $event, string $error, \DateTimeImmutable $now): int
    {
        $attempts = $event->attempts() + 1;
        $dead = self::diesAtNextFailure($event);

        return $this->db->update(sprintf(
            "UPDATE `%saxitrace_failed_event` SET `attempts` = %d, `next_attempt_at` = '%s', `last_error` = '%s', `status` = '%s' WHERE `id` = %d AND `status` = '%s'",
            $this->db->prefix(),
            $attempts,
            Time::utc($dead ? $now : $now->modify(sprintf('+%d seconds', self::backoffSeconds($attempts)))),
            $this->db->escape(self::bounded($error)),
            $dead ? self::STATUS_DEAD : self::STATUS_QUEUED,
            $event->id(),
            self::STATUS_QUEUED
        ));
    }

    /** Marks a row dead at once (the request was refused); returns the rows changed. */
    public function markDead(FailedEvent $event, string $error, \DateTimeImmutable $now): int
    {
        return $this->db->update(sprintf(
            "UPDATE `%saxitrace_failed_event` SET `attempts` = %d, `next_attempt_at` = '%s', `last_error` = '%s', `status` = '%s' WHERE `id` = %d",
            $this->db->prefix(),
            $event->attempts() + 1,
            Time::utc($now),
            $this->db->escape(self::bounded($error)),
            self::STATUS_DEAD,
            $event->id()
        ));
    }

    /** Deletes dead rows whose last attempt is older than {@see DEAD_RETENTION_DAYS} days. */
    public function pruneDead(\DateTimeImmutable $now): int
    {
        return $this->db->update(sprintf(
            "DELETE FROM `%saxitrace_failed_event` WHERE `status` = '%s' AND `next_attempt_at` < '%s'",
            $this->db->prefix(),
            self::STATUS_DEAD,
            Time::utc($now->modify(sprintf('-%d days', self::DEAD_RETENTION_DAYS)))
        ));
    }

    /**
     * Recomputes `retry_due_at` from the table: the earliest queued row, or '' when none.
     *
     * @param int|null $alsoDueAt another Unix time the lazy trigger must run at (a stale claim
     *                            to recover); the earlier of the two wins
     */
    public function refreshDueAt(?int $alsoDueAt = null): void
    {
        $rows = $this->db->select(sprintf(
            "SELECT MIN(`next_attempt_at`) AS `due` FROM `%saxitrace_failed_event` WHERE `status` = '%s'",
            $this->db->prefix(),
            self::STATUS_QUEUED
        ));
        $due = (string) ($rows[0]['due'] ?? '');
        $times = [];
        if ($due !== '') {
            $times[] = Time::fromUtc($due)->getTimestamp();
        }
        if ($alsoDueAt !== null && $alsoDueAt > 0) {
            $times[] = $alsoDueAt;
        }

        $this->state->set(StateStore::RETRY_DUE_AT, $times === [] ? '' : (string) min($times));
    }

    /** The Unix time the earliest queued row is due, or null when nothing is queued. */
    public function dueAt(): ?int
    {
        $raw = trim((string) $this->state->get(StateStore::RETRY_DUE_AT));

        return ctype_digit($raw) && (int) $raw > 0 ? (int) $raw : null;
    }

    /**
     * The stale-claim sweep failed on a row: the next sweep waits min(5 min x 2^(n-1), 6 h), so a
     * row that keeps failing never puts `retry_due_at` permanently in the past (a retry run on
     * every page view). Returns the Unix time the next sweep may run.
     */
    public function recordSweepFailure(\DateTimeImmutable $now): int
    {
        $failures = (int) $this->state->get(StateStore::SWEEP_FAILURES) + 1;
        $retryAt = $now->getTimestamp() + self::backoffSeconds($failures);
        $this->state->set(StateStore::SWEEP_FAILURES, (string) $failures);
        $this->state->set(StateStore::SWEEP_RETRY_AT, (string) $retryAt);

        return $retryAt;
    }

    public function clearSweepFailures(): void
    {
        if ($this->state->get(StateStore::SWEEP_FAILURES) !== null) {
            $this->state->delete(StateStore::SWEEP_FAILURES);
            $this->state->delete(StateStore::SWEEP_RETRY_AT);
        }
    }

    /** The Unix time before which the sweep waits after failures, or null. */
    public function sweepRetryAt(): ?int
    {
        $raw = trim((string) $this->state->get(StateStore::SWEEP_RETRY_AT));

        return ctype_digit($raw) ? (int) $raw : null;
    }

    /** Lowers `retry_due_at` to $when when that is earlier than the stored value. */
    public function markDueBy(\DateTimeImmutable $when): void
    {
        $current = $this->dueAt();
        if ($current === null || $when->getTimestamp() < $current) {
            $this->state->set(StateStore::RETRY_DUE_AT, (string) $when->getTimestamp());
        }
    }

    /**
     * The newest rows of every status, for the delivery log.
     *
     * @return list<FailedEvent>
     */
    public function recent(int $limit): array
    {
        return $this->events(sprintf(
            'SELECT * FROM `%saxitrace_failed_event` ORDER BY `id` DESC LIMIT %d',
            $this->db->prefix(),
            max(1, $limit)
        ));
    }

    /**
     * @return array{queued: int, parked: int, dead: int}
     */
    public function counts(): array
    {
        $counts = [self::STATUS_QUEUED => 0, self::STATUS_PARKED => 0, self::STATUS_DEAD => 0];
        foreach ($this->db->select(sprintf(
            'SELECT `status`, COUNT(*) AS `rows` FROM `%saxitrace_failed_event` GROUP BY `status`',
            $this->db->prefix()
        )) as $row) {
            $status = (string) ($row['status'] ?? '');
            if (array_key_exists($status, $counts)) {
                $counts[$status] = (int) $row['rows'];
            }
        }

        return ['queued' => $counts[self::STATUS_QUEUED], 'parked' => $counts[self::STATUS_PARKED], 'dead' => $counts[self::STATUS_DEAD]];
    }

    /** "Retry now": parked rows are queued again and every queued row becomes due at once. */
    public function makeQueuedDue(\DateTimeImmutable $now): int
    {
        $requeued = $this->requeueParked($now);
        $changed = $this->db->update(sprintf(
            "UPDATE `%saxitrace_failed_event` SET `next_attempt_at` = '%s' WHERE `status` = '%s'",
            $this->db->prefix(),
            Time::utc($now),
            self::STATUS_QUEUED
        ));
        $this->refreshDueAt();

        return max($requeued, $changed);
    }

    /** Parked rows become queued and due now with a fresh attempt count; returns how many. */
    public function requeueParked(\DateTimeImmutable $now): int
    {
        $changed = $this->db->update(sprintf(
            "UPDATE `%saxitrace_failed_event` SET `next_attempt_at` = '%s', `attempts` = 0, `status` = '%s' WHERE `status` = '%s'",
            $this->db->prefix(),
            Time::utc($now),
            self::STATUS_QUEUED,
            self::STATUS_PARKED
        ));
        if ($changed > 0) {
            $this->markDueBy($now);
        }

        return $changed;
    }

    /** True when a row of this event id and endpoint has the status (queued, parked or dead). */
    public function hasStatus(string $eventId, string $endpoint, string $status): bool
    {
        return $this->db->select(sprintf(
            "SELECT `id` FROM `%saxitrace_failed_event` WHERE `event_id` = '%s' AND `endpoint` = '%s' AND `status` = '%s' LIMIT 1",
            $this->db->prefix(),
            $this->db->escape($eventId),
            $this->db->escape($endpoint),
            $this->db->escape($status)
        )) !== [];
    }

    /** True when any row (queued, parked or dead) exists for this event id and endpoint. */
    public function hasAny(string $eventId, string $endpoint): bool
    {
        return $this->db->select(sprintf(
            "SELECT `id` FROM `%saxitrace_failed_event` WHERE `event_id` = '%s' AND `endpoint` = '%s' LIMIT 1",
            $this->db->prefix(),
            $this->db->escape($eventId),
            $this->db->escape($endpoint)
        )) !== [];
    }

    /** True when a delivery of this event id waits in the queue (not dead, not parked). */
    public function isQueued(string $eventId, string $endpoint): bool
    {
        return $this->db->select(sprintf(
            "SELECT `id` FROM `%saxitrace_failed_event` WHERE `event_id` = '%s' AND `endpoint` = '%s' AND `status` = '%s' LIMIT 1",
            $this->db->prefix(),
            $this->db->escape($eventId),
            $this->db->escape($endpoint),
            self::STATUS_QUEUED
        )) !== [];
    }

    /**
     * @return list<FailedEvent>
     */
    private function events(string $sql): array
    {
        $events = [];
        foreach ($this->db->select($sql) as $row) {
            $events[] = FailedEvent::fromRow($row);
        }

        return $events;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function insert(string $eventId, string $endpoint, int $storeId, array $payload, int $attempts, \DateTimeImmutable $next, string $error, string $status, \DateTimeImmutable $now): void
    {
        if ($endpoint !== self::ENDPOINT_PIXEL && $endpoint !== self::ENDPOINT_REFUND) {
            throw new \InvalidArgumentException(sprintf('Unknown endpoint "%s".', $endpoint));
        }
        if (array_key_exists('secretKey', $payload) || array_key_exists('secret_key', $payload)) {
            throw new \InvalidArgumentException('A queued payload never carries the secret key.');
        }

        $json = (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);

        $this->db->execute(sprintf(
            'INSERT INTO `%saxitrace_failed_event` (`event_id`, `endpoint`, `store_id`, `payload`, `attempts`, `next_attempt_at`, `last_error`, `status`, `created_at`)'
            . " VALUES ('%s', '%s', %d, '%s', %d, '%s', '%s', '%s', '%s')",
            $this->db->prefix(),
            $this->db->escape(substr($eventId, 0, 64)),
            $endpoint,
            $storeId,
            $this->db->escape($json),
            $attempts,
            Time::utc($next),
            $this->db->escape(self::bounded($error)),
            $status,
            Time::utc($now)
        ));
    }

    private static function bounded(string $error): string
    {
        return function_exists('mb_substr') ? mb_substr($error, 0, self::MAX_ERROR_LENGTH) : substr($error, 0, self::MAX_ERROR_LENGTH);
    }
}
