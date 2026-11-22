<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Adapter;

/**
 * register_shutdown_function(), preceded by fastcgi_finish_request() under PHP-FPM so the visitor
 * already has the page while the task runs. Without FastCGI (Apache mod_php) the task runs before
 * the connection closes; the lazy trigger only uses that path for admin requests.
 */
final class ShutdownScheduler implements DeferredTaskSchedulerInterface
{
    private bool $registered = false;

    /** @var list<callable> */
    private array $tasks = [];

    public function canFinishResponseFirst(): bool
    {
        return function_exists('fastcgi_finish_request') && PHP_SAPI === 'fpm-fcgi';
    }

    public function defer(callable $task): void
    {
        $this->tasks[] = $task;
        if ($this->registered) {
            return;
        }
        $this->registered = true;

        register_shutdown_function(function (): void {
            if ($this->canFinishResponseFirst()) {
                fastcgi_finish_request();
            }
            ignore_user_abort(true);
            foreach ($this->tasks as $task) {
                $task();
            }
        });
    }
}
