<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Support;

use Axitrace\OpenCart\Core\Adapter\EnvironmentInterface;

final class FakeEnvironment implements EnvironmentInterface
{
    private bool $devMode;

    /** @var array<string, string> */
    private array $env;

    /**
     * @param array<string, string> $env
     */
    public function __construct(bool $devMode = false, array $env = [])
    {
        $this->devMode = $devMode;
        $this->env = $env;
    }

    public function isDevMode(): bool
    {
        return $this->devMode;
    }

    public function env(string $name): ?string
    {
        $value = trim($this->env[$name] ?? '');

        return $value === '' ? null : $value;
    }
}
