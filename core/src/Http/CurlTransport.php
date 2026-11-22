<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Http;

use Axitrace\OpenCart\Core\Adapter\HttpResponse;
use Axitrace\OpenCart\Core\Adapter\HttpTransportInterface;

/**
 * The extension's only outbound HTTP client (A27, marketplace lint rule 2): cURL, POST only,
 * http(s) only, no redirect followed (one could carry the Authorization header to another host),
 * response body bounded. Never throws: a request without an HTTP response is status 0 with the
 * cURL error.
 */
final class CurlTransport implements HttpTransportInterface
{
    /** A response body is only read for an error code or a claim answer; anything longer is cut. */
    private const MAX_BODY_BYTES = 65536;

    private string $userAgent;

    public function __construct(string $userAgent)
    {
        $this->userAgent = $userAgent;
    }

    public function post(string $url, array $headers, string $body, int $connectTimeoutSeconds, int $totalTimeoutSeconds): HttpResponse
    {
        if (preg_match('#^https?://#i', $url) !== 1) {
            return HttpResponse::transportError('Only http(s) URLs can be posted to.');
        }
        if (!function_exists('curl_init')) {
            return HttpResponse::transportError('The PHP curl extension is not available.');
        }

        $handle = curl_init();
        if ($handle === false) {
            return HttpResponse::transportError('curl_init() failed.');
        }

        if (!isset($headers['User-Agent'])) {
            $headers['User-Agent'] = $this->userAgent;
        }
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }

        $responseHeaders = [];
        $responseBody = '';

        curl_setopt_array($handle, [
            CURLOPT_URL => $url,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_CONNECTTIMEOUT => $connectTimeoutSeconds,
            CURLOPT_TIMEOUT => $totalTimeoutSeconds,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$responseHeaders): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$responseBody): int {
                if (strlen($responseBody) < self::MAX_BODY_BYTES) {
                    $responseBody .= substr($chunk, 0, self::MAX_BODY_BYTES - strlen($responseBody));
                }

                return strlen($chunk);
            },
        ]);

        $ok = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $errno = curl_errno($handle);
        $error = curl_error($handle);
        if (PHP_VERSION_ID < 80000) {
            curl_close($handle);
        }
        unset($handle);

        if ($ok === false || $status === 0) {
            return HttpResponse::transportError(sprintf('cURL error %d: %s', $errno, $error));
        }

        return new HttpResponse($status, $responseHeaders, $responseBody);
    }
}
