<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Retry;

/** One `axitrace_failed_event` row (database values cast: drivers return strings). */
final class FailedEvent
{
    private int $id;
    private string $eventId;
    private string $endpoint;
    private int $storeId;
    private string $payload;
    private int $attempts;
    private string $status;
    private string $nextAttemptAt;
    private string $lastError;
    private string $createdAt;

    public function __construct(
        int $id,
        string $eventId,
        string $endpoint,
        int $storeId,
        string $payload,
        int $attempts,
        string $status,
        string $nextAttemptAt = '',
        string $lastError = '',
        string $createdAt = ''
    ) {
        $this->id = $id;
        $this->eventId = $eventId;
        $this->endpoint = $endpoint;
        $this->storeId = $storeId;
        $this->payload = $payload;
        $this->attempts = $attempts;
        $this->status = $status;
        $this->nextAttemptAt = $nextAttemptAt;
        $this->lastError = $lastError;
        $this->createdAt = $createdAt;
    }

    /**
     * @param array<string, string|null> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) ($row['id'] ?? 0),
            (string) ($row['event_id'] ?? ''),
            (string) ($row['endpoint'] ?? ''),
            (int) ($row['store_id'] ?? 0),
            (string) ($row['payload'] ?? ''),
            (int) ($row['attempts'] ?? 0),
            (string) ($row['status'] ?? ''),
            (string) ($row['next_attempt_at'] ?? ''),
            (string) ($row['last_error'] ?? ''),
            (string) ($row['created_at'] ?? '')
        );
    }

    public function id(): int { return $this->id; }
    public function eventId(): string { return $this->eventId; }
    public function endpoint(): string { return $this->endpoint; }
    public function storeId(): int { return $this->storeId; }
    public function payload(): string { return $this->payload; }
    public function attempts(): int { return $this->attempts; }
    public function status(): string { return $this->status; }
    /** UTC: next attempt of a queued row, last attempt of a dead or parked one. */
    public function nextAttemptAt(): string { return $this->nextAttemptAt; }
    public function lastError(): string { return $this->lastError; }
    public function createdAt(): string { return $this->createdAt; }

    public function isRefund(): bool
    {
        return $this->endpoint === FailedEventQueue::ENDPOINT_REFUND;
    }

    /**
     * @return array<string, mixed>|null null when the stored body is not a JSON object
     */
    public function decodedPayload(): ?array
    {
        $decoded = json_decode($this->payload, true);
        if (!is_array($decoded) || $decoded === [] || array_keys($decoded) === range(0, count($decoded) - 1)) {
            return null;
        }

        $payload = [];
        foreach ($decoded as $key => $value) {
            $payload[(string) $key] = $value;
        }

        return $payload;
    }
}
