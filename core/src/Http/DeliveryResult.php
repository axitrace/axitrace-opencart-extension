<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Http;

final class DeliveryResult
{
    private string $outcome;

    private ?int $httpStatus;

    private string $error;

    private ?string $costKeyHeader;

    /**
     * @param string      $outcome       a {@see DeliveryOutcome} value
     * @param int|null    $httpStatus    null when no HTTP response was received
     * @param string      $error         short, PII-free description of a failure ('' on success)
     * @param string|null $costKeyHeader value of the x-axitrace-cost-key response header, if any
     */
    public function __construct(string $outcome, ?int $httpStatus = null, string $error = '', ?string $costKeyHeader = null)
    {
        $this->outcome = $outcome;
        $this->httpStatus = $httpStatus;
        $this->error = $error;
        $this->costKeyHeader = $costKeyHeader;
    }

    public static function retry(string $error): self
    {
        return new self(DeliveryOutcome::RETRY, null, $error);
    }

    public function outcome(): string { return $this->outcome; }
    public function httpStatus(): ?int { return $this->httpStatus; }
    public function error(): string { return $this->error; }
    public function costKeyHeader(): ?string { return $this->costKeyHeader; }

    public function isSent(): bool
    {
        return $this->outcome === DeliveryOutcome::SENT;
    }

    public function isFinalFailure(): bool
    {
        return DeliveryOutcome::isFinalFailure($this->outcome);
    }
}
