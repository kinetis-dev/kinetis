<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Tests\Fixtures;

use Closure;
use RuntimeException;

/**
 * Counts every closure the fixture workflows run, in this process. A
 * hook set for a name runs once, the next time that name is called.
 */
final class Probe
{
    /** @var array<string, int> */
    public array $counts = [];

    /** @var array<string, int> the time() of each name's last call */
    public array $calledAt = [];

    /** @var array<string, Closure(): void> */
    public array $hooks = [];

    /** @var list<string> StepFailed messages a fixture saw, in order */
    public array $failures = [];

    public string $label = 'worker';

    public function call(string $name): string
    {
        $this->counts[$name] = ($this->counts[$name] ?? 0) + 1;
        $this->calledAt[$name] = time();
        $label = $this->label;
        $hook = $this->hooks[$name] ?? null;
        unset($this->hooks[$name]);
        $hook?->__invoke();

        return $label;
    }

    public function fail(string $name): never
    {
        $this->call($name);

        throw new RuntimeException("{$name} is down");
    }

    public function count(string $name): int
    {
        return $this->counts[$name] ?? 0;
    }
}
