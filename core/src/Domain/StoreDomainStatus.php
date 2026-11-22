<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Domain;

/**
 * The last store domain claim outcome of one store, as stored in `domain_status`: what AxiTrace
 * answered for each host, and the error code when the claim itself failed.
 */
final class StoreDomainStatus
{
    public const VERIFIED = 'verified';
    public const PENDING = 'pending';

    /** Error codes set by the extension itself (AxiTrace's own codes are stored as they come). */
    public const ERROR_NO_PUBLIC_KEY = 'no_public_key';
    public const ERROR_NO_STORE_HOST = 'no_store_host';
    public const ERROR_UNREACHABLE = 'unreachable';
    /** "Auto-verification needs the store at the root of its domain". */
    public const ERROR_SUBDIRECTORY = 'store_in_subdirectory';

    private int $checkedAt;

    /** @var list<array{host: string, status: string, reason: string|null, browser_events_rejected: bool}> */
    private array $hosts;

    private ?string $error;

    /**
     * @param list<array{host: string, status: string, reason: string|null, browser_events_rejected: bool}> $hosts
     */
    public function __construct(int $checkedAt, array $hosts, ?string $error)
    {
        $this->checkedAt = $checkedAt;
        $this->hosts = $hosts;
        $this->error = $error;
    }

    public function checkedAt(): int { return $this->checkedAt; }
    /** @return list<array{host: string, status: string, reason: string|null, browser_events_rejected: bool}> */
    public function hosts(): array { return $this->hosts; }
    public function error(): ?string { return $this->error; }

    public function isVerified(): bool
    {
        if ($this->hosts === []) {
            return false;
        }
        foreach ($this->hosts as $host) {
            if ($host['status'] !== self::VERIFIED) {
                return false;
            }
        }

        return true;
    }

    public static function fromJson(?string $raw): ?self
    {
        if ($raw === null || trim($raw) === '') {
            return null;
        }
        $value = json_decode($raw, true);
        if (!is_array($value)) {
            return null;
        }

        return new self(
            isset($value['checked_at']) && is_int($value['checked_at']) ? $value['checked_at'] : 0,
            self::hostsOf(isset($value['hosts']) && is_array($value['hosts']) ? $value['hosts'] : []),
            isset($value['error']) && is_string($value['error']) ? $value['error'] : null
        );
    }

    /**
     * @param array<mixed> $raw
     *
     * @return list<array{host: string, status: string, reason: string|null, browser_events_rejected: bool}>
     */
    public static function hostsOf(array $raw): array
    {
        $hosts = [];
        foreach ($raw as $entry) {
            if (!is_array($entry) || !isset($entry['host'], $entry['status']) || !is_string($entry['host']) || !is_string($entry['status'])) {
                continue;
            }
            $hosts[] = [
                'host' => $entry['host'],
                'status' => $entry['status'],
                'reason' => isset($entry['reason']) && is_string($entry['reason']) ? $entry['reason'] : null,
                'browser_events_rejected' => ($entry['browser_events_rejected'] ?? false) === true,
            ];
        }

        return $hosts;
    }

    /**
     * @return array{host: string, status: string, reason: string|null, browser_events_rejected: bool}|null
     */
    public function host(string $host): ?array
    {
        foreach ($this->hosts as $entry) {
            if ($entry['host'] === $host) {
                return $entry;
            }
        }

        return null;
    }

    public function toJson(): string
    {
        return (string) json_encode(
            ['checked_at' => $this->checkedAt, 'hosts' => $this->hosts, 'error' => $this->error],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
        );
    }
}
