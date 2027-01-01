<?php

declare(strict_types=1);

namespace Kinetis\Container;

use Closure;

/**
 * A single service registration: how to build it, whether the built
 * instance should be cached (shared) or rebuilt on every resolution, and
 * whether AppScope::boot() builds it (eager).
 *
 * @template-contravariant TScope of \Psr\Container\ContainerInterface
 */
final class Binding
{
    private ?object $instance = null;

    /**
     * @param Closure(TScope): mixed $factory called with the scope resolving it
     */
    public function __construct(
        public readonly Closure $factory,
        public readonly bool $shared = true,
        public readonly bool $eager = false,
    ) {}

    public function resolved(): ?object
    {
        return $this->instance;
    }

    public function remember(object $instance): void
    {
        $this->instance = $instance;
    }
}
