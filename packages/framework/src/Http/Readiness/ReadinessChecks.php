<?php

declare(strict_types=1);

namespace Kinetis\Http\Readiness;

use Kinetis\Async\FiberPool;
use Kinetis\Logging\SafeLogger;
use LogicException;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Revolt\EventLoop;
use Revolt\EventLoop\Suspension;
use Throwable;

/**
 * The worker's readiness checks and the state of their last run.
 * BootSequence binds one instance on the application scope before any
 * package bootstrap runs, so a bootstrap adds its checks with add().
 * Adding does no I/O and registers nothing on the event loop.
 *
 * probe() runs every check in its own Fiber and waits for all of them
 * under one deadline of {@see DEADLINE} seconds. A check that throws, or
 * has not returned when the deadline fires, fails. A late check is
 * abandoned rather than cancelled: a pooled link has no cancellation,
 * and the waiter it abandons still receives its link and releases it.
 *
 * One run at a time: a probe arriving while a run is in flight waits
 * for that run's outcome, and a probe within {@see REUSE} seconds of the
 * last outcome reuses it. A check whose Fiber is still outstanding from
 * an earlier run is not started again and fails the new run, so at most
 * one abandoned Fiber exists per check.
 *
 * Failures are logged at warning level with the check name and message,
 * through SafeLogger: these calls run inside pool Fibers and the
 * deadline callback, where a throwing logger must not escape. The
 * outcome names only the failed checks.
 */
final class ReadinessChecks
{
    public const float DEADLINE = 2.0;

    public const float REUSE = 1.0;

    /** @var array<string, ReadinessCheck> */
    private array $checks = [];

    /** @var array<string, true> checks whose Fiber has not returned, from any run */
    private array $outstanding = [];

    /** @var array<string, true> checks the current run still waits for */
    private array $pending = [];

    /** @var array<string, true> checks that failed in the current run */
    private array $failures = [];

    /** @var list<Suspension<list<string>>> */
    private array $waiters = [];

    private bool $running = false;

    private int $run = 0;

    private ?string $timer = null;

    /** @var list<string>|null */
    private ?array $outcome = null;

    private int $outcomeAt = 0;

    /**
     * @throws LogicException when a check with the same name was added
     */
    public function add(ReadinessCheck $check): void
    {
        $name = $check->name();

        if (isset($this->checks[$name])) {
            throw new LogicException("A readiness check named \"{$name}\" is already registered.");
        }

        $this->checks[$name] = $check;
    }

    /**
     * Runs the checks, or joins the run in flight, and returns the names
     * of the failed checks in registration order: an empty list means
     * ready.
     *
     * @return list<string>
     */
    public function probe(LoggerInterface $logger): array
    {
        if (!$this->running && $this->outcome !== null && hrtime(true) - $this->outcomeAt < (int) (self::REUSE * 1e9)) {
            return $this->outcome;
        }

        if (!$this->running) {
            $this->start($logger);
        }

        if (!$this->running) {
            // Every check returned before start() did.
            /** @var list<string> */
            return $this->outcome;
        }

        /** @var Suspension<list<string>> $suspension */
        $suspension = EventLoop::getSuspension();
        $this->waiters[] = $suspension;

        return $suspension->suspend();
    }

    private function start(LoggerInterface $logger): void
    {
        $this->running = true;
        $run = ++$this->run;

        foreach ($this->checks as $name => $check) {
            if (isset($this->outstanding[$name])) {
                $this->failures[$name] = true;
                SafeLogger::log($logger, LogLevel::WARNING, 'Readiness check "{check}" is still running from an earlier probe.', ['check' => $name]);
            } else {
                $this->pending[$name] = true;
            }
        }

        if ($this->pending === []) {
            $this->finish($logger);

            return;
        }

        $this->timer = EventLoop::delay(self::DEADLINE, function () use ($run, $logger): void {
            $this->timer = null;

            if ($this->running && $this->run === $run) {
                $this->finish($logger);
            }
        });

        $pool = FiberPool::instance();

        foreach (array_keys($this->pending) as $name) {
            // @phpstan-ignore offsetAccess.notFound (a pending name is a registered check's name)
            $check = $this->checks[$name];
            $this->outstanding[$name] = true;

            $pool->submit(function () use ($check, $name, $run, $logger): void {
                $this->runCheck($check, $name, $run, $logger);
            });
        }
    }

    /**
     * The body of one check's pool Fiber: runs the check, then reports its
     * outcome to run $run if that run is still the one in flight.
     */
    private function runCheck(ReadinessCheck $check, string $name, int $run, LoggerInterface $logger): void
    {
        $failure = null;

        try {
            $check->check();
        } catch (Throwable $e) {
            $failure = $e;
        }

        unset($this->outstanding[$name]);

        if ($failure !== null) {
            SafeLogger::log($logger, LogLevel::WARNING, 'Readiness check "{check}" failed: {message}', [
                'check' => $name,
                'message' => $failure->getMessage(),
                'exception' => $failure,
            ]);
        }

        // A check abandoned by an earlier run reports to nobody.
        if (!$this->running || $this->run !== $run) {
            return;
        }

        unset($this->pending[$name]);

        if ($failure !== null) {
            $this->failures[$name] = true;
        }

        if ($this->pending === []) {
            $this->finish($logger);
        }
    }

    private function finish(LoggerInterface $logger): void
    {
        if ($this->timer !== null) {
            EventLoop::cancel($this->timer);
            $this->timer = null;
        }

        $failed = [];

        foreach (array_keys($this->checks) as $name) {
            if (isset($this->pending[$name])) {
                SafeLogger::log($logger, LogLevel::WARNING, 'Readiness check "{check}" did not finish within {deadline} s.', [
                    'check' => $name,
                    'deadline' => self::DEADLINE,
                ]);
            }

            if (isset($this->pending[$name]) || isset($this->failures[$name])) {
                $failed[] = $name;
            }
        }

        $waiters = $this->waiters;
        $this->waiters = [];
        $this->pending = [];
        $this->failures = [];
        $this->running = false;
        $this->outcome = $failed;
        $this->outcomeAt = hrtime(true);

        foreach ($waiters as $waiter) {
            $waiter->resume($failed);
        }
    }
}
