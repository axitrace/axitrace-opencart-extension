<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Adapter;

/**
 * The extension's only outbound HTTP call (server to server, to the configured AxiTrace tracking
 * domain or axitrace.com). Never throws: a request that got no HTTP response comes back as
 * {@see HttpResponse::$status} 0 with the transport error.
 */
interface HttpTransportInterface
{
    /**
     * @param array<string, string> $headers
     */
    public function post(string $url, array $headers, string $body, int $connectTimeoutSeconds, int $totalTimeoutSeconds): HttpResponse;
}
