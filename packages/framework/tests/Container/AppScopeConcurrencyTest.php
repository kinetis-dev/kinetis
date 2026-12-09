<?php

declare(strict_types=1);

namespace Kinetis\Tests\Container;

use Closure;
use Kinetis\Container\AppScope;
use Kinetis\Container\Exception\CircularDependencyException;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Revolt\EventLoop;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * AppScope resolution with several Fibers resolving at once, each on a
 * Revolt callback Fiber, against factories that suspend the way one
 * opening a connection does.
 */
final class AppScopeConcurrencyTest extends TestCase
{
    public function test_concurrent_fibers_share_one_construction_of_a_shared_binding(): void
    {
        $runs = 0;
        $app = new AppScope();
        $app->bind('pool', static function () use (&$runs): stdClass {
            $runs++;
            self::pause(0.01);

            return new stdClass();
        });
        $app->boot();

        $results = self::inFibers(
            static fn (): mixed => $app->get('pool'),
            static fn (): mixed => $app->get('pool'),
            static fn (): mixed => $app->get('pool'),
        );

        self::assertInstanceOf(stdClass::class, $results[0]);
        self::assertSame($results[0], $results[1]);
        self::assertSame($results[0], $results[2]);
        self::assertSame(1, $runs);
        self::assertSame($results[0], $app->get('pool'));
    }

    public function test_concurrent_fibers_each_build_a_transient_binding(): void
    {
        $runs = 0;
        $app = new AppScope();
        $app->bind('connection', static function () use (&$runs): stdClass {
            $runs++;
            self::pause(0.01);

            return new stdClass();
        }, shared: false);
        $app->boot();

        $results = self::inFibers(
            static fn (): mixed => $app->get('connection'),
            static fn (): mixed => $app->get('connection'),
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
     */
    public function test_a_failing_construction_reaches_every_waiter_and_is_retried_later(): void
    {
        $runs = 0;
        $app = new AppScope();
        $app->bind('pool', static function () use (&$runs): stdClass {
            $runs++;
            self::pause(0.01);

            if ($runs === 1) {
                throw new RuntimeException('connect failed');
            }

            return new stdClass();
        });
        $app->boot();

        $results = self::inFibers(
            static fn (): mixed => $app->get('pool'),
            static fn (): mixed => $app->get('pool'),
        );

        self::assertInstanceOf(RuntimeException::class, $results[0]);
        self::assertSame('connect failed', $results[0]->getMessage());
        self::assertSame($results[0], $results[1]);
        self::assertSame(1, $runs);

        $retried = self::inFibers(static fn (): mixed => $app->get('pool'));

        self::assertInstanceOf(stdClass::class, $retried[0]);
        self::assertSame(2, $runs);
    }

    public function test_a_cycle_within_one_fiber_is_still_circular(): void
    {
        $app = new AppScope();
        $app->bind('x', static function (ContainerInterface $c): stdClass {
            self::pause(0.001);

            return (object) ['y' => $c->get('y')];
        });
        $app->bind('y', static fn (ContainerInterface $c): stdClass => (object) ['x' => $c->get('x')]);
        $app->boot();

        $results = self::inFibers(static fn (): mixed => $app->get('x'));

        self::assertInstanceOf(CircularDependencyException::class, $results[0]);
        self::assertSame('Circular dependency detected: x -> y -> x', $results[0]->getMessage());
    }

    /**
     * One Fiber holds x and needs y while another holds y and needs x.
     * Waiting would never end, so the Fiber that would close the loop
     * is refused, and the failure reaches the other one through the
     * construction it was waiting on. The guard turns a hang into a
     * failure.
     */
    public function test_a_cycle_across_fibers_is_circular_rather_than_a_deadlock(): void
    {
        $app = new AppScope();
        $app->bind('x', static function (ContainerInterface $c): stdClass {
            self::pause(0.01);

            return (object) ['y' => $c->get('y')];
        });
        $app->bind('y', static function (ContainerInterface $c): stdClass {
            self::pause(0.02);

            return (object) ['x' => $c->get('x')];
        });
        $app->boot();

        $results = self::inFibers(
            static fn (): mixed => $app->get('x'),
            static fn (): mixed => $app->get('y'),
        );

        self::assertInstanceOf(CircularDependencyException::class, $results[1]);
        self::assertSame('Circular dependency detected: y -> x -> y', $results[1]->getMessage());
        self::assertSame($results[1], $results[0], 'the Fiber waiting on y receives the failure of its construction');
    }

    public function test_no_resolution_state_outlives_the_fibers(): void
    {
        $app = new AppScope();
        $app->bind('pool', static function (): stdClass {
            self::pause(0.01);

            return new stdClass();
        });
        $app->bind('broken', static function (): never {
            self::pause(0.01);

            throw new RuntimeException('broken');
        });
        $app->boot();

        self::inFibers(
            static fn (): mixed => $app->get('pool'),
            static fn (): mixed => $app->get('pool'),
            static fn (): mixed => $app->get('broken'),
            static fn (): mixed => $app->get('broken'),
        );
        \gc_collect_cycles();

        foreach (['resolving', 'waitingOn'] as $property) {
            $map = new \ReflectionProperty(AppScope::class, $property)->getValue($app);
            self::assertInstanceOf(\WeakMap::class, $map);
            self::assertCount(0, $map, $property);
        }

        self::assertSame([], new \ReflectionProperty(AppScope::class, 'owners')->getValue($app));
        self::assertSame([], new \ReflectionProperty(AppScope::class, 'waiters')->getValue($app));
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
