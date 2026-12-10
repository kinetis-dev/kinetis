<?php

declare(strict_types=1);

namespace Kinetis\Tests\Container;

use Closure;
use Kinetis\Container\AppScope;
use Kinetis\Container\Constructions;
use Kinetis\Container\Exception\CircularDependencyException;
use Kinetis\Container\RequestScope;
use Kinetis\Tests\Container\Fixtures\Counter;
use Kinetis\Tests\Container\Fixtures\ServiceA;
use Kinetis\Tests\Container\Fixtures\ServiceB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Revolt\EventLoop;
use RuntimeException;
use stdClass;
use Throwable;

use function Kinetis\Async\concurrently;

/**
 * AppScope and RequestScope resolution with several Fibers resolving at
 * once, each on a Revolt callback Fiber, against factories that suspend
 * the way one opening a connection does.
 */
final class ContainerConcurrencyTest extends TestCase
{
    /**
     * Each case builds a container holding the given bindings, as
     * id => [factory, shared].
     *
     * @return iterable<string, array{Closure(array<string, array{Closure, bool}>): ContainerInterface}>
     */
    public static function scopes(): iterable
    {
        yield 'AppScope' => [static function (array $bindings): AppScope {
            $app = new AppScope();

            foreach ($bindings as $id => [$factory, $shared]) {
                $app->bind($id, $factory, $shared);
            }

            $app->boot();

            return $app;
        }];

        yield 'RequestScope' => [static function (array $bindings): RequestScope {
            $app = new AppScope();
            $app->boot();
            $scope = $app->createRequestScope();

            foreach ($bindings as $id => [$factory, $shared]) {
                $scope->bind($id, $factory, $shared);
            }

            return $scope;
        }];
    }

    /**
     * @param Closure(array<string, array{Closure, bool}>): ContainerInterface $scope
     */
    #[DataProvider('scopes')]
    public function test_concurrent_fibers_share_one_construction_of_a_shared_binding(Closure $scope): void
    {
        $runs = 0;
        $container = $scope(['pool' => [static function () use (&$runs): stdClass {
            $runs++;
            self::pause(0.01);

            return new stdClass();
        }, true]]);

        $results = self::inFibers(
            static fn (): mixed => $container->get('pool'),
            static fn (): mixed => $container->get('pool'),
            static fn (): mixed => $container->get('pool'),
        );

        self::assertInstanceOf(stdClass::class, $results[0]);
        self::assertSame($results[0], $results[1]);
        self::assertSame($results[0], $results[2]);
        self::assertSame(1, $runs);
        self::assertSame($results[0], $container->get('pool'));
    }

    /**
     * The tasks of one request's `concurrently()` call resolve the same
     * not-yet-built service: one builds it and the other receives it.
     */
    public function test_concurrently_tasks_of_one_request_share_one_construction(): void
    {
        $runs = 0;
        $app = new AppScope();
        $app->boot();
        $scope = $app->createRequestScope();
        $scope->bind('pool', static function () use (&$runs): stdClass {
            $runs++;
            self::pause(0.01);

            return new stdClass();
        });

        [$results] = self::inFibers(static fn (): array => concurrently([
            static fn (): mixed => $scope->get('pool'),
            static fn (): mixed => $scope->get('pool'),
        ]));

        self::assertIsArray($results);
        self::assertInstanceOf(stdClass::class, $results[0]);
        self::assertSame($results[0], $results[1]);
        self::assertSame(1, $runs);
    }

    /**
     * A class RequestScope autowires is shared for the rest of the
     * request, so it is constructed once too, even when building it
     * suspends on a dependency.
     */
    public function test_an_autowired_class_is_constructed_once_per_request_scope(): void
    {
        $runs = 0;
        $app = new AppScope();
        $app->boot();
        $scope = $app->createRequestScope();
        $scope->bind(ServiceA::class, static function () use (&$runs): ServiceA {
            $runs++;
            self::pause(0.01);

            return new ServiceA(new Counter());
        }, shared: false);

        $results = self::inFibers(
            static fn (): mixed => $scope->get(ServiceB::class),
            static fn (): mixed => $scope->get(ServiceB::class),
        );

        self::assertInstanceOf(ServiceB::class, $results[0]);
        self::assertSame($results[0], $results[1]);
        self::assertSame(1, $runs);
    }

    /**
     * @param Closure(array<string, array{Closure, bool}>): ContainerInterface $scope
     */
    #[DataProvider('scopes')]
    public function test_concurrent_fibers_each_build_a_transient_binding(Closure $scope): void
    {
        $runs = 0;
        $container = $scope(['connection' => [static function () use (&$runs): stdClass {
            $runs++;
            self::pause(0.01);

            return new stdClass();
        }, false]]);

        $results = self::inFibers(
            static fn (): mixed => $container->get('connection'),
            static fn (): mixed => $container->get('connection'),
        );

        self::assertInstanceOf(stdClass::class, $results[0]);
        self::assertInstanceOf(stdClass::class, $results[1]);
        self::assertNotSame($results[0], $results[1]);
        self::assertSame(2, $runs);
    }

    /**
     * Every waiter receives the very exception the constructing Fiber
     * raised, and nothing is remembered, so the next resolution builds
     * again.
     *
     * @param Closure(array<string, array{Closure, bool}>): ContainerInterface $scope
     */
    #[DataProvider('scopes')]
    public function test_a_failing_construction_reaches_every_waiter_and_is_retried_later(Closure $scope): void
    {
        $runs = 0;
        $container = $scope(['pool' => [static function () use (&$runs): stdClass {
            $runs++;
            self::pause(0.01);

            if ($runs === 1) {
                throw new RuntimeException('connect failed');
            }

            return new stdClass();
        }, true]]);

        $results = self::inFibers(
            static fn (): mixed => $container->get('pool'),
            static fn (): mixed => $container->get('pool'),
        );

        self::assertInstanceOf(RuntimeException::class, $results[0]);
        self::assertSame('connect failed', $results[0]->getMessage());
        self::assertSame($results[0], $results[1]);
        self::assertSame(1, $runs);

        $retried = self::inFibers(static fn (): mixed => $container->get('pool'));

        self::assertInstanceOf(stdClass::class, $retried[0]);
        self::assertSame(2, $runs);
    }

    /**
     * @param Closure(array<string, array{Closure, bool}>): ContainerInterface $scope
     */
    #[DataProvider('scopes')]
    public function test_a_cycle_within_one_fiber_is_still_circular(Closure $scope): void
    {
        $container = $scope([
            'x' => [static function (ContainerInterface $c): stdClass {
                self::pause(0.001);

                return (object) ['y' => $c->get('y')];
            }, true],
            'y' => [static fn (ContainerInterface $c): stdClass => (object) ['x' => $c->get('x')], true],
        ]);

        $results = self::inFibers(static fn (): mixed => $container->get('x'));

        self::assertInstanceOf(CircularDependencyException::class, $results[0]);
        self::assertSame('Circular dependency detected: x -> y -> x', $results[0]->getMessage());
    }

    /**
     * One Fiber holds x and needs y while another holds y and needs x.
     * Waiting would never end, so the Fiber that would close the loop
     * is refused, and the failure reaches the other one through the
     * construction it was waiting on. The guard turns a hang into a
     * failure.
     *
     * @param Closure(array<string, array{Closure, bool}>): ContainerInterface $scope
     */
    #[DataProvider('scopes')]
    public function test_a_cycle_across_fibers_is_circular_rather_than_a_deadlock(Closure $scope): void
    {
        $container = $scope([
            'x' => [static function (ContainerInterface $c): stdClass {
                self::pause(0.01);

                return (object) ['y' => $c->get('y')];
            }, true],
            'y' => [static function (ContainerInterface $c): stdClass {
                self::pause(0.02);

                return (object) ['x' => $c->get('x')];
            }, true],
        ]);

        $results = self::inFibers(
            static fn (): mixed => $container->get('x'),
            static fn (): mixed => $container->get('y'),
        );

        self::assertInstanceOf(CircularDependencyException::class, $results[1]);
        self::assertSame('Circular dependency detected: y -> x -> y', $results[1]->getMessage());
        self::assertSame($results[1], $results[0], 'the Fiber waiting on y receives the failure of its construction');
    }

    /**
     * x's factory runs a task, on a Fiber of its own, that resolves x.
     * The task would wait for x while x's factory waits for the task, so
     * the task is refused as a cycle instead.
     *
     * @param Closure(array<string, array{Closure, bool}>): ContainerInterface $scope
     */
    #[DataProvider('scopes')]
    public function test_a_factory_resolving_its_own_id_from_a_fiber_it_starts_is_circular(Closure $scope): void
    {
        $container = $scope([
            'x' => [static fn (ContainerInterface $c): stdClass => (object) ['tasks' => concurrently([
                static fn (): mixed => $c->get('x'),
            ])], true],
        ]);

        $results = self::inFibers(static fn (): mixed => $container->get('x'));

        self::assertInstanceOf(CircularDependencyException::class, $results[0]);
        self::assertSame('Circular dependency detected: x -> x', $results[0]->getMessage());
    }

    /**
     * The same, with the Fiber started further down x's construction and
     * holding a chain of its own: the path runs from x through the
     * factory that started the Fiber and back.
     *
     * @param Closure(array<string, array{Closure, bool}>): ContainerInterface $scope
     */
    #[DataProvider('scopes')]
    public function test_a_cycle_through_a_started_fiber_names_its_whole_path(Closure $scope): void
    {
        $container = $scope([
            'x' => [static fn (ContainerInterface $c): stdClass => (object) ['y' => $c->get('y')], true],
            'y' => [static fn (ContainerInterface $c): stdClass => (object) ['tasks' => concurrently([
                static fn (): mixed => $c->get('z'),
            ])], true],
            'z' => [static fn (ContainerInterface $c): stdClass => (object) ['x' => $c->get('x')], true],
        ]);

        $results = self::inFibers(static fn (): mixed => $container->get('x'));

        self::assertInstanceOf(CircularDependencyException::class, $results[0]);
        self::assertSame('Circular dependency detected: z -> x -> y -> z', $results[0]->getMessage());
    }

    /**
     * @param Closure(array<string, array{Closure, bool}>): ContainerInterface $scope
     */
    #[DataProvider('scopes')]
    public function test_no_resolution_state_outlives_the_fibers(Closure $scope): void
    {
        $container = $scope([
            'pool' => [static function (): stdClass {
                self::pause(0.01);

                return new stdClass();
            }, true],
            'broken' => [static function (): never {
                self::pause(0.01);

                throw new RuntimeException('broken');
            }, true],
        ]);

        self::inFibers(
            static fn (): mixed => $container->get('pool'),
            static fn (): mixed => $container->get('pool'),
            static fn (): mixed => $container->get('broken'),
            static fn (): mixed => $container->get('broken'),
        );
        \gc_collect_cycles();

        $constructions = new \ReflectionProperty($container, 'constructions')->getValue($container);
        self::assertInstanceOf(Constructions::class, $constructions);

        foreach (['resolving', 'waitingOn'] as $property) {
            $map = new \ReflectionProperty(Constructions::class, $property)->getValue($constructions);
            self::assertInstanceOf(\WeakMap::class, $map);
            self::assertCount(0, $map, $property);
        }

        self::assertSame([], new \ReflectionProperty(Constructions::class, 'owners')->getValue($constructions));
        self::assertSame([], new \ReflectionProperty(Constructions::class, 'waiters')->getValue($constructions));
    }

    private static function pause(float $seconds): void
    {
        $suspension = EventLoop::getSuspension();
        EventLoop::delay($seconds, $suspension->resume(...));
        $suspension->suspend();
    }

    /**
     * Runs each task on its own Revolt callback Fiber and returns what
     * each returned or threw, by position. Fails after two seconds
     * instead of hanging.
     *
     * @return array<int, mixed>
     */
    private static function inFibers(Closure ...$tasks): array
    {
        $results = [];
        $pending = \count($tasks);
        $main = EventLoop::getSuspension();

        foreach ($tasks as $index => $task) {
            EventLoop::queue(static function () use ($index, $task, &$results, &$pending, $main): void {
                try {
                    $results[$index] = $task();
                } catch (Throwable $e) {
                    $results[$index] = $e;
                }

                if (--$pending === 0) {
                    $main->resume();
                }
            });
        }

        $guard = EventLoop::delay(2, static fn () => $main->throw(new RuntimeException('the Fibers did not finish within 2 seconds')));

        try {
            $main->suspend();
        } finally {
            EventLoop::cancel($guard);
        }

        ksort($results);

        return $results;
    }
}
