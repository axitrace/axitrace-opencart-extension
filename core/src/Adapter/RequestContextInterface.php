<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Adapter;

/**
 * The parts of the current HTTP request the core reads (attribution snapshot, page context).
 */
interface RequestContextInterface
{
    /**
     * @return array<string, string>
     */
    public function cookies(): array;

    /**
     * @return array<string, mixed>
     */
    public function query(): array;

    /** The client IP as OpenCart resolves it, or ''. */
    public function clientIp(): string;

    public function userAgent(): string;

    /** Scheme, host and path of the request, without the query string, or ''. */
    public function url(): string;
}
