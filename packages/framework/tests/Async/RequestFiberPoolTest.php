<?php

declare(strict_types=1);

namespace Kinetis\Tests\Async;

use Fiber;
use Kinetis\Async\RequestFiberPool;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use WeakReference;

final class RequestFiberPoolTest extends TestCase
{
    public function test_a_fiber_whose_job_threw_is_not_run_again(): void
    {
        $pool = new RequestFiberPool();
        $fibers = [];

        try {
            $pool->run(static function () use (&$fibers): void {
                $fibers[] = Fiber::getCurrent();

                throw new RuntimeException('job failed');
            });
            self::fail('the job\'s throw did not reach run()');
        } catch (RuntimeException $e) {
            self::assertSame('job failed', $e->getMessage());
        }

        $pool->run(static function () use (&$fibers): void {
            $fibers[] = Fiber::getCurrent();
        });

        self::assertCount(2, $fibers);
        self::assertInstanceOf(Fiber::class, $fibers[0]);
        self::assertTrue($fibers[0]->isTerminated());
        self::assertNotSame($fibers[0], $fibers[1]);
    }

    public function test_a_parked_fiber_runs_the_next_job(): void
    {
        $pool = new RequestFiberPool();
        $fibers = [];
        $record = static function () use (&$fibers): void {
            $fibers[] = Fiber::getCurrent();
        };

        $pool->run($record);
        $pool->run($record);

        self::assertCount(2, $fibers);
        self::assertSame($fibers[0], $fibers[1]);
    }

    public function test_a_job_started_while_another_is_suspended_runs_on_its_own_fiber(): void
    {
        $pool = new RequestFiberPool();
        $fibers = [];
        $record = static function () use (&$fibers): void {
            $fibers[] = Fiber::getCurrent();
            Fiber::suspend();
        };

        $pool->run($record);
        $pool->run($record);

        self::assertCount(2, $fibers);
        self::assertNotSame($fibers[0], $fibers[1]);

        // Both jobs finish and park; the next two jobs reuse both Fibers.
        $fibers[1]->resume();
        $fibers[0]->resume();
        $pool->run($record);
        $pool->run($record);

        self::assertSame([$fibers[0], $fibers[1]], [$fibers[2], $fibers[3]]);
    }

    public function test_a_parked_fiber_holds_nothing_of_the_job_it_ran(): void
    {
        $pool = new RequestFiberPool();
        $request = new stdClass();
        $released = WeakReference::create($request);
        $fiber = null;

        $pool->run(static function () use ($request, &$fiber): void {
            $fiber = Fiber::getCurrent();
            $request->handled = true;
        });
        unset($request);

        // Freed by reference counting alone, while its Fiber is parked.
        self::assertInstanceOf(Fiber::class, $fiber);
        self::assertTrue($fiber->isSuspended());
        self::assertNull($released->get());
    }
}
