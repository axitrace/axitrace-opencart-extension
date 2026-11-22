<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Domain;

/**
 * One store and the bare storefront hosts it is reached on (lower-case, no scheme, port or path).
 * A store installed in a subdirectory (`https://example.com/shop/`) cannot auto-verify: AxiTrace
 * fetches the proof from the root of the host.
 */
final class StoreHosts
{
    private int $storeId;

    /** @var list<string> */
    private array $hosts;

    private bool $inSubdirectory;

    /**
     * @param list<string> $hosts normalized and unique
     */
    public function __construct(int $storeId, array $hosts, bool $inSubdirectory = false)
    {
        $this->storeId = $storeId;
        $this->hosts = $hosts;
        $this->inSubdirectory = $inSubdirectory;
    }

    /**
     * @param list<string> $urls the store's `url` and `ssl` (HTTP_SERVER / HTTPS_SERVER for store 0)
     */
    public static function fromUrls(int $storeId, array $urls): self
    {
        $hosts = [];
        $inSubdirectory = false;
        foreach ($urls as $url) {
            $host = self::normalizeHost($url);
            if ($host === '') {
                continue;
            }
            $path = (string) parse_url(strpos($url, '://') === false ? 'http://' . $url : $url, PHP_URL_PATH);
            if (trim($path, '/') !== '') {
                $inSubdirectory = true;
            }
            if (!in_array($host, $hosts, true)) {
                $hosts[] = $host;
            }
        }

        return new self($storeId, $hosts, $inSubdirectory);
    }

    public function storeId(): int { return $this->storeId; }
    /** @return list<string> */
    public function hosts(): array { return $this->hosts; }
    public function inSubdirectory(): bool { return $this->inSubdirectory; }

    /**
     * The bare host of a URL or an HTTP Host header: lower-case, without port, path or trailing
     * dot; '' when it is not a host name AxiTrace could accept.
     */
    public static function normalizeHost(string $domain): string
    {
        $host = strtolower(trim($domain));
        $host = (string) preg_replace('#^[a-z][a-z0-9+.\-]*://#', '', $host);
        $host = explode('/', $host, 2)[0];
        $host = rtrim(explode(':', $host, 2)[0], '.');

        return $host !== '' && strlen($host) <= 253 && preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/', $host) === 1 ? $host : '';
    }
}
