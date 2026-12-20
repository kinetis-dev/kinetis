<?php

declare(strict_types=1);

namespace Kinetis\Async;

use Closure;
use Fiber;

/**
 * The Fibers a server runtime adapter serves requests on. A Fiber that
 * has run a request parks (a raw `Fiber::suspend()`, with this pool
 * holding the only reference) and runs the next one, so a request does
 * not pay for creating and destroying a Fiber of its own.
 *
 * A Fiber is checked out while its job runs, suspensions included, and
 * parks only once the job has returned: for a request, after its
 * response and the release of its request scope. The pool grows to the
 * most requests ever in flight at once, which the per-process connection
 * limit bounds, and keeps every Fiber it grew to.
 *
 * A throw that leaves the job ends the Fiber, which never parks again,
 * and propagates to whoever started or last resumed it. Parked Fibers
 * are never resumed except to run a job: dropping the pool destroys them
 * where they wait.
 *
 * Unlike {@see FiberPool}, it has no idle cap and is not shared
 * process-wide: each server owns one.
 */
final class RequestFiberPool
{
    /** @var list<Fiber<Closure(): void, Closure(): void, never, null>> */
    private array $parked = [];

    /**
     * Runs $job on a parked Fiber, or on a new one when none is parked,
     * and returns once $job returns or first suspends.
     *
     * @param Closure(): void $job
     */
    public function run(Closure $job): void
    {
        $fiber = array_pop($this->parked);

        if ($fiber === null) {
            /** @var Fiber<Closure(): void, Closure(): void, never, null> $fiber */
            $fiber = new Fiber($this->serve(...));
            $fiber->start($job);

            return;
        }

        $fiber->resume($job);
    }

    /**
     * The loop of one pooled Fiber: run the job, drop it so nothing of
     * that request stays referenced from a parked Fiber, park, and run
     * the job it is resumed with.
     *
     * @param Closure(): void $job
     */
    private function serve(Closure $job): never
    {
        while (true) {
            $job();
            unset($job);

            /** @var Fiber<Closure(): void, Closure(): void, never, null> $self the running Fiber is this pooled one */
            $self = Fiber::getCurrent();
            $this->parked[] = $self;
            unset($self);

            /** @var Closure(): void $job only run() resumes a parked Fiber */
            $job = Fiber::suspend();
        }
    }
}
