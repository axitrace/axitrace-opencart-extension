<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Support;

use Axitrace\OpenCart\Core\Adapter\DeferredTaskSchedulerInterface;

final class FakeScheduler implements DeferredTaskSchedulerInterface
{
    public bool $fpm;

    /** @var list<callable> */
    public array $tasks = [];

    public function __construct(bool $fpm = true)
    {
        $this->fpm = $fpm;
    }

    public function canFinishResponseFirst(): bool
    {
        return $this->fpm;
    }

    public function defer(callable $task): void
    {
        $this->tasks[] = $task;
    }

    public function runAll(): void
    {
        $tasks = $this->tasks;
        $this->tasks = [];
        foreach ($tasks as $task) {
            $task();
        }
    }
}
