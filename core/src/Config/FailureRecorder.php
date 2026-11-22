<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Config;

use Axitrace\OpenCart\Core\Adapter\ClockInterface;
use Axitrace\OpenCart\Core\Adapter\LoggerInterface;
use Axitrace\OpenCart\Core\Install\StateStore;

/**
 * Records failures in the OpenCart log and in `axitrace_state`, so the settings page can show
 * them. Each entry is keyed by failure code (first_at, last_at, count, latest message): clearing one
 * code after a success never erases another one.
 *
 * - `last_failure`, per store: failures of one store's orders and settings.
 * - `queue_failure`, shop-wide ({@see recordGlobal()}): failures of the retry queue, which every
 *   store shares.
 *
 * A failure repeating on every request does not write on every request: a recorded entry is
 * updated at most once every {@see UPDATE_INTERVAL_SECONDS}, so `count` is a lower bound. Every
 * occurrence is still logged.
 *
 * A failure about one order (delivery failed, could not be queued) names it as the entry's
 * subject: the entry keeps the latest message and the last {@see MAX_SUBJECTS} orders affected,
 * and a new order is always written. {@see clearSubject()} removes one order after its own
 * success; the entry goes away only when no affected order is left, so a success of another
 * order never hides a failure. Once more orders were affected than the list holds (`overflow`),
 * the entry stays until the merchant dismisses it ({@see clear()}): the list cannot prove the
 * others were delivered.
 */
final class FailureRecorder
{
    public const UPDATE_INTERVAL_SECONDS = 600;

    private const MAX_MESSAGE_LENGTH = 512;

    public const MAX_SUBJECTS = 20;

    private StateStore $state;

    private LoggerInterface $logger;

    private ClockInterface $clock;

    public function __construct(StateStore $state, LoggerInterface $logger, ClockInterface $clock)
    {
        $this->state = $state;
        $this->logger = $logger;
        $this->clock = $clock;
    }

    /**
     * @param bool $critical true for a failure that switches a feature off (logged as critical)
     */
    public function record(string $code, string $message, int $storeId, bool $critical = false, ?string $subject = null): void
    {
        $this->log($message, $critical);
        $this->upsert(StateStore::LAST_FAILURE, $storeId, $code, $message, $subject);
    }

    /** A failure of the shared retry queue, or one whose store is not known. */
    public function recordGlobal(string $code, string $message, bool $critical = false, ?string $subject = null): void
    {
        $this->log($message, $critical);
        $this->upsert(StateStore::QUEUE_FAILURE, StateStore::GLOBAL_STORE, $code, $message, $subject);
    }

    /** One affected order succeeded: it leaves the entry; the entry goes when none is left. */
    public function clearSubject(string $code, string $subject, int $storeId): void
    {
        $entries = $this->entries(StateStore::LAST_FAILURE, $storeId);
        if (!isset($entries[$code]) || !in_array($subject, $entries[$code]['subjects'], true)) {
            return;
        }
        $entries[$code]['subjects'] = array_values(array_diff($entries[$code]['subjects'], [$subject]));
        if ($entries[$code]['subjects'] === [] && !$entries[$code]['overflow']) {
            unset($entries[$code]);
        }
        $this->write(StateStore::LAST_FAILURE, $storeId, $entries);
    }

    public function clear(string $code, int $storeId): void
    {
        $this->remove(StateStore::LAST_FAILURE, $storeId, $code);
    }

    public function clearGlobal(string $code): void
    {
        $this->remove(StateStore::QUEUE_FAILURE, StateStore::GLOBAL_STORE, $code);
    }

    /**
     * The failures of the store, newest first.
     *
     * @return list<array{code: string, message: string, first_at: string, last_at: string, count: int, subjects: list<string>, overflow: bool}>
     */
    public function all(int $storeId): array
    {
        return self::newestFirst($this->entries(StateStore::LAST_FAILURE, $storeId));
    }

    /**
     * The store's failures and the queue's, newest first: what the health panel shows.
     *
     * @return list<array{code: string, message: string, first_at: string, last_at: string, count: int, subjects: list<string>, overflow: bool}>
     */
    public function allWithGlobal(int $storeId): array
    {
        return self::newestFirst(array_merge(
            array_values($this->entries(StateStore::QUEUE_FAILURE, StateStore::GLOBAL_STORE)),
            array_values($this->entries(StateStore::LAST_FAILURE, $storeId))
        ));
    }

    private function log(string $message, bool $critical): void
    {
        if ($critical) {
            $this->logger->critical($message);

            return;
        }
        $this->logger->error($message);
    }

    private function upsert(string $name, int $storeId, string $code, string $message, ?string $subject): void
    {
        $now = $this->clock->now();
        $at = $now->format(DATE_ATOM);
        $entries = $this->entries($name, $storeId);
        $message = function_exists('mb_substr') ? mb_substr($message, 0, self::MAX_MESSAGE_LENGTH) : (string) substr($message, 0, self::MAX_MESSAGE_LENGTH);

        if (isset($entries[$code])) {
            $newSubject = $subject !== null && !in_array($subject, $entries[$code]['subjects'], true);
            if (!$newSubject && $now->getTimestamp() - self::time($entries[$code]['last_at']) < self::UPDATE_INTERVAL_SECONDS) {
                return;
            }
            $entries[$code]['last_at'] = $at;
            $entries[$code]['count']++;
            $entries[$code]['message'] = $message;
            if ($newSubject) {
                $entries[$code]['subjects'][] = (string) $subject;
                if (count($entries[$code]['subjects']) > self::MAX_SUBJECTS) {
                    $entries[$code]['subjects'] = array_slice($entries[$code]['subjects'], -self::MAX_SUBJECTS);
                    $entries[$code]['overflow'] = true;
                }
            }
        } else {
            $entries[$code] = ['code' => $code, 'message' => $message, 'first_at' => $at, 'last_at' => $at, 'count' => 1, 'subjects' => $subject !== null ? [$subject] : [], 'overflow' => false];
        }

        $this->write($name, $storeId, $entries);
    }

    private function remove(string $name, int $storeId, string $code): void
    {
        $entries = $this->entries($name, $storeId);
        if (!isset($entries[$code])) {
            return;
        }

        unset($entries[$code]);
        $this->write($name, $storeId, $entries);
    }

    /**
     * @return array<string, array{code: string, message: string, first_at: string, last_at: string, count: int, subjects: list<string>, overflow: bool}>
     */
    private function entries(string $name, int $storeId): array
    {
        $raw = (string) $this->state->get($name, $storeId);
        if (trim($raw) === '') {
            return [];
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            $this->logger->error(sprintf('AxiTrace state %s is not valid JSON (%s); the recorded failures were reset.', $name, json_last_error_msg()));

            return [];
        }

        $entries = [];
        foreach ($decoded as $entry) {
            if (!is_array($entry) || !isset($entry['code']) || !is_string($entry['code']) || $entry['code'] === '') {
                continue;
            }
            $entries[$entry['code']] = [
                'code' => $entry['code'],
                'message' => isset($entry['message']) && is_string($entry['message']) ? $entry['message'] : '',
                'first_at' => isset($entry['first_at']) && is_string($entry['first_at']) ? $entry['first_at'] : '',
                'last_at' => isset($entry['last_at']) && is_string($entry['last_at']) ? $entry['last_at'] : '',
                'count' => isset($entry['count']) && is_int($entry['count']) && $entry['count'] > 0 ? $entry['count'] : 1,
                'subjects' => self::subjects($entry['subjects'] ?? []),
                'overflow' => ($entry['overflow'] ?? false) === true,
            ];
        }

        return $entries;
    }

    /**
     * @param array<string, array{code: string, message: string, first_at: string, last_at: string, count: int, subjects: list<string>, overflow: bool}> $entries
     */
    private function write(string $name, int $storeId, array $entries): void
    {
        if ($entries === []) {
            $this->state->delete($name, $storeId);

            return;
        }

        $this->state->set(
            $name,
            json_encode($entries, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR),
            $storeId
        );
    }

    /**
     * @param list<array{code: string, message: string, first_at: string, last_at: string, count: int, subjects: list<string>, overflow: bool}>|array<string, array{code: string, message: string, first_at: string, last_at: string, count: int, subjects: list<string>, overflow: bool}> $entries
     *
     * @return list<array{code: string, message: string, first_at: string, last_at: string, count: int, subjects: list<string>, overflow: bool}>
     */
    private static function newestFirst(array $entries): array
    {
        $entries = array_reverse(array_values($entries));
        usort($entries, static function (array $a, array $b): int {
            return self::time($b['last_at']) <=> self::time($a['last_at']);
        });

        return $entries;
    }

    /**
     * @param mixed $raw
     *
     * @return list<string>
     */
    private static function subjects($raw): array
    {
        $subjects = [];
        if (is_array($raw)) {
            foreach ($raw as $subject) {
                if (is_string($subject) || is_int($subject)) {
                    $subjects[] = (string) $subject;
                }
            }
        }

        return array_slice($subjects, -self::MAX_SUBJECTS);
    }

    private static function time(string $atom): int
    {
        $time = strtotime($atom);

        return $time === false ? 0 : $time;
    }
}
