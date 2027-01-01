<?php

declare(strict_types=1);

namespace Kinetis\Container;

use Kinetis\Container\Exception\ContainerException;
use Kinetis\Container\Exception\NotFoundException;
use Closure;
use Psr\Container\ContainerInterface;
use Throwable;

/**
 * The ephemeral, per-request container. Created fresh for every incoming
 * request and discarded via dispose() when the request completes.
 *
 * RequestScope::class resolves to this scope itself, so anything resolved
 * through it (middleware, a controller) can constructor-inject the scope
 * of its own request, unless a binding or instance this scope holds for
 * that id replaces it.
 *
 * Resolution order for an id with no local binding or provided instance:
 *   1. The binding AppScope::bindRequestScoped() declared for it, built
 *      on this scope as one of its own.
 *   2. Delegate to AppScope, but only if AppScope has an *explicit*
 *      registration for it, never an implicit one.
 *   3. Otherwise, autowire it locally. The instance is cached only for the
 *      remainder of this request (in this container's own binding table,
 *      which is wiped on dispose()); it is never promoted to AppScope.
 *
 * This is what keeps an accidental `$container->get(SomeUnregisteredClass::class)`
 * from turning into a persistent, cross-request singleton.
 *
 * Fibers of one request (the tasks `concurrently()` runs, for example)
 * may resolve at once, and a factory may suspend; a shared id is still
 * constructed once per request ({@see Constructions}).
 */
final class RequestScope implements ContainerInterface
{
    /**
     * Each id's registration, in registration order: the Binding while it
     * has no instance, then the instance itself once instance() stored
     * it or a shared resolution built it, at the same key. Keeping the
     * object rather than a resolved Binding avoids building a Binding and
     * an unused factory closure for every instance this scope holds.
     *
     * @var array<string, Binding<RequestScope>|object>
     */
    private array $bindings = [];

    /**
     * What provide() handed this scope, answering each id the binding
     * table does not hold. The array is the provider's own, shared
     * between every scope it is handed to, never written here.
     *
     * @var array<string, object>
     */
    private array $provided = [];

    /**
     * Created by the first resolution that builds through a factory or
     * a constructor; a scope answering only from instances and AppScope
     * creates none.
     */
    private ?Constructions $constructions = null;

    /** @var list<callable(): void> */
    private array $disposeCallbacks = [];

    private bool $disposed = false;

    /**
     * @param array<string, Binding<RequestScope>> $declared AppScope's request-scoped
     *        bindings, shared between every scope it creates and never
     *        written here; see AppScope::bindRequestScoped().
     */
    public function __construct(
        private readonly AppScope $parent,
        private readonly array $declared = [],
    ) {}

    /**
     * @param (Closure(RequestScope): mixed)|string|null $concrete
     */
    public function bind(string $id, Closure|string|null $concrete = null, bool $shared = true): void
    {
        $this->assertNotDisposed();
        $this->bindings[$id] = new Binding($this->normalizeConcrete($id, $concrete), $shared);
    }

    public function instance(string $id, object $instance): void
    {
        $this->assertNotDisposed();
        $this->remember($id, $instance);
    }

    /**
     * Registers each of $instances under its id, as instance() would, for
     * a caller that hands every scope the same worker-lifetime instances:
     * the array is kept as it is rather than copied into this scope's
     * binding table. Each replaces a binding this scope already has for
     * its id, and a later bind() or instance() for its id replaces it.
     *
     * @internal Kernel's per-worker instances.
     * @param array<string, object> $instances
     */
    public function provide(array $instances): void
    {
        $this->assertNotDisposed();

        // A scope that holds no binding yet has none to replace.
        if ($this->bindings !== []) {
            foreach ($instances as $id => $_) {
                unset($this->bindings[$id]);
            }
        }

        $this->provided = $instances;
    }

    #[\Override]
    public function has(string $id): bool
    {
        return isset($this->bindings[$id]) || isset($this->provided[$id]) || isset($this->declared[$id]) || $this->parent->has($id) || class_exists($id);
    }

    /**
     * Whether something actually registered this id: a local binding,
     * a request-scoped one declared on AppScope, or an explicit one on
     * AppScope. A declared binding and the scope's own RequestScope::class
     * stop counting once the scope is disposed, as its local bindings do.
     *
     * has() cannot answer that question: it also reports true for any
     * autowirable class, because get() would indeed return one. This
     * distinguishes "a middleware registered this" from "this is merely
     * a class that exists", which is what a caller needs when the
     * difference between the two is a wiring mistake.
     */
    public function isRegistered(string $id): bool
    {
        return isset($this->bindings[$id]) || isset($this->provided[$id]) || $this->parent->has($id)
            || (!$this->disposed && (isset($this->declared[$id]) || $id === self::class));
    }

    #[\Override]
    public function get(string $id): mixed
    {
        $this->assertNotDisposed();

        return $this->resolve($id);
    }

    /**
     * Registers a callback to run when this scope is disposed, the
     * generic hook mechanism the request lifecycle/reset protocol (DB
     * transaction rollback, releasing pooled connections, Fiber GC, ...)
     * is meant to attach to, without RequestScope needing to know about
     * any of those specifically.
     *
     * @param callable(): void $callback
     */
    public function onDispose(callable $callback): void
    {
        $this->assertNotDisposed();
        $this->disposeCallbacks[] = $callback;
    }

    /**
     * Runs every registered dispose callback, marks this scope disposed,
     * then discards all request-scoped bindings and instances, all of
     * it regardless of whether a callback failed or a released
     * instance's own destructor threw. A hook or a destructor throwing
     * must never leave this scope un-disposed, or its bindings would
     * leak into whatever reuses this object next. Every callback still
     * gets to run even if an earlier one throws; the first failure (if
     * any) is rethrown only after all of them, and the wipe, have
     * completed.
     *
     * The disposed flag is set before the release rather than after it,
     * and each release that can hold an object or a callable is contained
     * on its own, for the reasons {@see AppScope::dispose()} states:
     * releasing the last reference to a service runs its destructor, that
     * destructor must not be able to resolve anything from a half-wiped
     * scope, and PHP surfaces its exception from the assignment that
     * triggered it.
     *
     * Must be called once the request finishes; the container must not be
     * reused or held onto past that point.
     */
    public function dispose(): void
    {
        $firstError = null;

        foreach ($this->disposeCallbacks as $callback) {
            try {
                $callback();
            } catch (Throwable $e) {
                $firstError ??= $e;
            }
        }

        // The loop variable still holds the last callback. Released here,
        // its destruction belongs to the contained property clear below;
        // left in place it happens as dispose() unwinds, outside every
        // guard, where what it captured replaces the reported failure.
        unset($callback);

        $this->disposed = true;

        // A destructor is the one thing PHPStan cannot see here:
        // replacing a collection that holds objects or callables destroys
        // them, and PHP surfaces a __destruct() exception from the
        // assignment itself. Each such release is contained so one of them
        // cannot abandon the collection after it. The resolution state is
        // left alone: a Fiber still resolving or waiting unwinds through
        // it, and every later get() is refused before it reads any of it.

        try {
            $this->bindings = [];
        // @phpstan-ignore-next-line catch.neverThrown
        } catch (Throwable $e) {
            $firstError ??= $e;
        }

        try {
            $this->provided = [];
        // @phpstan-ignore-next-line catch.neverThrown
        } catch (Throwable $e) {
            $firstError ??= $e;
        }

        try {
            $this->disposeCallbacks = [];
        // @phpstan-ignore-next-line catch.neverThrown
        } catch (Throwable $e) {
            $firstError ??= $e;
        }

        if ($firstError !== null) {
            throw $firstError;
        }
    }

    /**
     * The application scope this request scope belongs to, for the
     * consumer that mints further per-unit-of-work scopes itself (a
     * queue worker creating a fresh scope per job, via
     * AppScope::createRequestScope()). Not a bypass for ordinary
     * resolution: get() with its explicit-delegation rule remains the
     * way to resolve services here.
     */
    public function appScope(): AppScope
    {
        return $this->parent;
    }

    public function isDisposed(): bool
    {
        return $this->disposed;
    }

    private function resolve(string $id): mixed
    {
        $binding = $this->bindings[$id] ?? null;

        if ($binding !== null && !$binding instanceof Binding) {
            return $binding;
        }

        if ($binding?->resolved() !== null) {
            return $binding->resolved();
        }

        if ($binding === null && isset($this->provided[$id])) {
            return $this->provided[$id];
        }

        // Answered here rather than registered on every scope, so a scope
        // holds no reference to itself.
        if ($binding === null && $id === self::class) {
            return $this;
        }

        // An autowired class whose build runs no code of its own cannot
        // reach a cycle or suspend, so there is no construction to track:
        // nothing can ask for it while it is being built.
        if ($binding === null && !isset($this->declared[$id]) && $this->parent->buildsBare($id)) {
            $instance = new $id();
            $this->remember($id, $instance);

            return $instance;
        }

        // A declared binding builds like a local one; its instance is
        // remembered in this scope's own table, never on the Binding,
        // which every scope shares.
        $binding ??= $this->declared[$id] ?? null;

        if ($binding === null && $this->parent->has($id)) {
            return $this->parent->get($id);
        }

        if ($binding === null && !class_exists($id)) {
            throw NotFoundException::forId($id);
        }

        // $binding is null for an autowired class, which is shared for
        // the rest of the request; the nullsafe is required.
        // @phpstan-ignore-next-line nullsafe.neverNull
        $shared = $binding?->shared ?? true;

        return ($this->constructions ??= new Constructions())->build($id, $shared, function () use ($id, $binding, $shared): mixed {
            $instance = $binding !== null
                ? ($binding->factory)($this)
                : Autowire::instantiate($id, $this);

            if ($shared) {
                $this->remember($id, $instance);
            }

            return $instance;
        });
    }

    /**
     * Stores $instance as $id's resolution, at $id's existing position.
     * An instance that is itself a Binding is wrapped in a resolved one,
     * so an entry's own type always tells a registration from a
     * resolution; anything but an object goes the same way, and
     * Binding::remember() refuses it.
     */
    private function remember(string $id, mixed $instance): void
    {
        if (\is_object($instance) && !$instance instanceof Binding) {
            $this->bindings[$id] = $instance;

            return;
        }

        $binding = new Binding(static fn (): mixed => $instance);
        // @phpstan-ignore argument.type (Binding::remember()'s object type is what refuses a non-object, as the docblock says)
        $binding->remember($instance);
        $this->bindings[$id] = $binding;
    }

    /**
     * @param (Closure(RequestScope): mixed)|string|null $concrete
     * @return Closure(RequestScope): mixed
     */
    private function normalizeConcrete(string $id, Closure|string|null $concrete): Closure
    {
        if ($concrete === null) {
            $class = $this->assertClassString($id);

            return static fn (ContainerInterface $c): object => Autowire::instantiate($class, $c);
        }

        if (is_string($concrete)) {
            $class = $this->assertClassString($concrete);

            return static fn (ContainerInterface $c): object => Autowire::instantiate($class, $c);
        }

        return $concrete;
    }

    /**
     * @return class-string
     */
    private function assertClassString(string $id): string
    {
        if (!class_exists($id)) {
            throw new ContainerException(
                "Cannot bind \"{$id}\": no concrete implementation was given and \"{$id}\" is not an existing class."
            );
        }

        return $id;
    }

    private function assertNotDisposed(): void
    {
        if ($this->disposed) {
            throw new ContainerException('This request scope has already been disposed and cannot be reused.');
        }
    }
}
