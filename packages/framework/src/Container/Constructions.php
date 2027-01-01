<?php

declare(strict_types=1);

namespace Kinetis\Container;

use Closure;
use Fiber;
use Kinetis\Container\Exception\CircularDependencyException;
use Revolt\EventLoop;
use Revolt\EventLoop\Suspension;
use Throwable;
use WeakMap;

/**
 * The constructions one container has in progress, for {@see AppScope}
 * and {@see RequestScope} alike, where several Fibers may resolve at once
 * and a factory may suspend.
 *
 * A resolution chain belongs to the Fiber running it (`{main}` included),
 * so cycle detection never sees another Fiber's chain. A Fiber that asks
 * for a shared id another Fiber is constructing waits for that
 * construction and receives the same instance, or the same exception.
 *
 * A wait that could never end is raised as a
 * CircularDependencyException instead. Before it waits, a Fiber follows
 * the chain of owners, each waiting on the next. The chain is a cycle
 * when it reaches the asking Fiber itself, or a Fiber still running
 * beneath it: one whose factory started the asking Fiber and has not
 * regained control since.
 *
 * @internal
 */
final class Constructions
{
    /**
     * Each resolving Fiber's chain of ids in progress, keyed by the
     * Fiber, or by this object for `{main}`, which has no Fiber object.
     * An entry is removed once its chain is empty, and a Fiber that ends
     * mid-chain takes its entry with it.
     *
     * @var WeakMap<object, array<string, true>>
     */
    private WeakMap $resolving;

    /**
     * The Fiber (or this object, for `{main}`) constructing each shared
     * id right now.
     *
     * @var array<string, object>
     */
    private array $owners = [];

    /**
     * The Fibers waiting for each shared id under construction.
     *
     * @var array<string, list<Suspension<mixed>>>
     */
    private array $waiters = [];

    /**
     * The id each waiting Fiber waits for, which is what the cycle check
     * across Fibers follows.
     *
     * @var WeakMap<object, string>
     */
    private WeakMap $waitingOn;

    public function __construct()
    {
        $this->resolving = new WeakMap();
        $this->waitingOn = new WeakMap();
    }

    /**
     * The current Fiber's chain followed by $id, for a failure that names
     * the path that led to it.
     *
     * @return list<string>
     */
    public function pathTo(string $id): array
    {
        return [...array_keys($this->resolving[$this->current()] ?? []), $id];
    }

    /**
     * Runs $build for $id on the current Fiber's chain and returns what it
     * built. With $shared, another Fiber asking for $id meanwhile waits
     * for this construction instead of starting its own.
     *
     * @param Closure(): mixed $build
     * @throws CircularDependencyException when $id is already on the
     *     current Fiber's chain, or waiting for it could never end
     */
    public function build(string $id, bool $shared, Closure $build): mixed
    {
        $fiber = $this->current();
        $chain = $this->resolving[$fiber] ?? [];

        if (isset($chain[$id])) {
            throw CircularDependencyException::forPath([...array_keys($chain), $id]);
        }

        if ($shared && isset($this->owners[$id])) {
            return $this->await($fiber, $chain, $id);
        }

        if ($shared) {
            $this->owners[$id] = $fiber;
        }

        $failure = null;
        $instance = null;

        try {
            $this->resolving[$fiber] = [...$chain, $id => true];

            try {
                $instance = $build();
            } finally {
                if ($chain === []) {
                    unset($this->resolving[$fiber]);
                } else {
                    $this->resolving[$fiber] = $chain;
                }
            }

            return $instance;
        } catch (Throwable $e) {
            $failure = $e;

            throw $e;
        } finally {
            if ($shared) {
                $this->settle($id, $instance, $failure);
            }
        }
    }

    private function current(): object
    {
        return Fiber::getCurrent() ?? $this;
    }

    /**
     * Waits for the Fiber constructing $id and returns what it built, or
     * raises what it raised. A wait whose chain of waiting owners leads
     * back to $fiber, or to a Fiber running beneath it, would never end,
     * so it is refused as a cycle instead, its path running through every
     * Fiber on that chain.
     *
     * @param array<string, true> $chain
     */
    private function await(object $fiber, array $chain, string $id): mixed
    {
        $path = [...array_keys($chain), $id];
        $owned = $id;
        // @phpstan-ignore offsetAccess.notFound (build() awaits only an id another Fiber owns)
        $owner = $this->owners[$id];

        while (true) {
            $ownerChain = array_keys($this->resolving[$owner] ?? []);
            $position = array_search($owned, $ownerChain, true);
            $path = [...$path, ...($position === false ? [] : array_slice($ownerChain, $position + 1))];

            if ($owner === $fiber) {
                throw CircularDependencyException::forPath($path);
            }

            // The owner started this Fiber, directly or through others,
            // and regains control only when it suspends: its factory
            // reaches this Fiber, which closes the path where it began.
            if ($owner instanceof Fiber && $owner->isRunning()) {
                throw CircularDependencyException::forPath([...$path, $path[0]]);
            }

            // A waiter whose construction has just settled has not run
            // again yet, so it may still name an id nobody owns any more.
            $next = $this->waitingOn[$owner] ?? null;

            if ($next === null || !isset($this->owners[$next])) {
                break;
            }

            $path[] = $next;
            $owned = $next;
            $owner = $this->owners[$next];
        }

        $suspension = EventLoop::getSuspension();
        $this->waiters[$id][] = $suspension;
        $this->waitingOn[$fiber] = $id;

        try {
            return $suspension->suspend();
        } finally {
            unset($this->waitingOn[$fiber]);
        }
    }

    /**
     * Ends the construction of $id and hands its outcome to every Fiber
     * waiting for it: the instance, or the very exception the
     * constructing Fiber raised.
     */
    private function settle(string $id, mixed $instance, ?Throwable $failure): void
    {
        $waiters = $this->waiters[$id] ?? [];
        unset($this->owners[$id], $this->waiters[$id]);

        foreach ($waiters as $waiter) {
            if ($failure !== null) {
                $waiter->throw($failure);
            } else {
                $waiter->resume($instance);
            }
        }
    }
}
