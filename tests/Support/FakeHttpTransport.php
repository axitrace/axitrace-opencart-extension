<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Support;

use Axitrace\OpenCart\Core\Adapter\HttpResponse;
use Axitrace\OpenCart\Core\Adapter\HttpTransportInterface;

/** Answers from a queue (default 200) and records every request. */
final class FakeHttpTransport implements HttpTransportInterface
{
    /** @var list<array{url: string, headers: array<string, string>, body: string}> */
    public array $requests = [];

    /** @var list<HttpResponse> */
    private array $responses = [];

    public function willAnswer(HttpResponse ...$responses): self
    {
        foreach ($responses as $response) {
            $this->responses[] = $response;
        }

        return $this;
    }

    public function post(string $url, array $headers, string $body, int $connectTimeoutSeconds, int $totalTimeoutSeconds): HttpResponse
    {
        $this->requests[] = ['url' => $url, 'headers' => $headers, 'body' => $body];

        return array_shift($this->responses) ?? new HttpResponse(200, [], '{"success":true}');
    }

    /**
     * @return array<string, mixed>
     */
    public function body(int $index): array
    {
        $decoded = json_decode($this->requests[$index]['body'] ?? '', true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @return list<string>
     */
    public function urls(): array
    {
        return array_column($this->requests, 'url');
    }
}
