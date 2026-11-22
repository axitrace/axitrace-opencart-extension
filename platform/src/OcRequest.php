<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Platform;

use Axitrace\OpenCart\Core\Adapter\RequestContextInterface;

/** RequestContextInterface on OpenCart's `request` object (cookie, get, server arrays). */
final class OcRequest implements RequestContextInterface
{
    /** @var object */
    private $request;

    /**
     * @param object $request OpenCart's `request` registry object
     */
    public function __construct($request)
    {
        $this->request = $request;
    }

    public function cookies(): array
    {
        $cookies = [];
        foreach ((array) ($this->request->cookie ?? []) as $name => $value) {
            if (is_string($value)) {
                $cookies[(string) $name] = $value;
            }
        }

        return $cookies;
    }

    public function query(): array
    {
        $query = [];
        foreach ((array) ($this->request->get ?? []) as $name => $value) {
            $query[(string) $name] = $value;
        }

        return $query;
    }

    public function clientIp(): string
    {
        return $this->server('REMOTE_ADDR');
    }

    public function userAgent(): string
    {
        return $this->server('HTTP_USER_AGENT');
    }

    public function url(): string
    {
        $host = $this->server('HTTP_HOST');
        if ($host === '') {
            return '';
        }
        $https = $this->server('HTTPS');
        $scheme = $https !== '' && strtolower($https) !== 'off' ? 'https' : 'http';
        $path = (string) parse_url($this->server('REQUEST_URI'), PHP_URL_PATH);

        return $scheme . '://' . $host . ($path !== '' ? $path : '/');
    }

    public function host(): string
    {
        return $this->server('HTTP_HOST');
    }

    public function route(): string
    {
        $route = $this->request->get['route'] ?? '';

        return is_string($route) ? $route : '';
    }

    /**
     * @return mixed
     */
    public function get(string $name)
    {
        return $this->request->get[$name] ?? null;
    }

    /**
     * @return array<string, mixed>
     */
    public function post(): array
    {
        $post = [];
        foreach ((array) ($this->request->post ?? []) as $name => $value) {
            $post[(string) $name] = $value;
        }

        return $post;
    }

    private function server(string $name): string
    {
        $value = $this->request->server[$name] ?? '';

        return is_scalar($value) ? trim((string) $value) : '';
    }
}
