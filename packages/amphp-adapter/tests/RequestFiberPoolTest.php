<?php

declare(strict_types=1);

namespace Kinetis\AmphpAdapter\Tests;

use Fiber;
use Kinetis\AmphpAdapter\RequestFiberPool;
use PHPUnit\Framework\TestCase;
use RuntimeException;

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
}
