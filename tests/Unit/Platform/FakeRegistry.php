<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Unit\Platform;

/** OpenCart's registry with the objects the platform glue uses, as plain stand-ins. */
final class FakeRegistry
{
    /** @var array<string, object> */
    public array $objects;

    public FakeLog $log;

    /**
     * @param array<string, mixed> $get
     * @param array<string, mixed> $post
     */
    public function __construct(object $db, array $get = [], array $post = [])
    {
        $this->log = new FakeLog();
        $this->objects = [
            'db' => $db,
            'log' => $this->log,
            'config' => new class () {
                /** @return mixed */
                public function get(string $key)
                {
                    return ['config_store_id' => 0, 'config_language_id' => 1, 'config_url' => 'http://shop.example.com/'][$key] ?? null;
                }
            },
            'request' => (object) ['get' => $get, 'post' => $post, 'server' => ['REMOTE_ADDR' => '203.0.113.7'], 'cookie' => []],
            'session' => (object) ['data' => []],
        ];
    }

    public function get(string $name): ?object
    {
        return $this->objects[$name] ?? null;
    }
}
