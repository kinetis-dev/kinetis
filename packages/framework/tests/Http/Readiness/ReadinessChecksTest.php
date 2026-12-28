<?php

declare(strict_types=1);

namespace Kinetis\Tests\Http\Readiness;

use Error;
use Kinetis\Async\Timer;
use Kinetis\Http\Readiness\ReadinessChecks;
use Kinetis\Tests\Fixtures\InMemoryLogger;
use LogicException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Revolt\EventLoop;

use function Kinetis\Async\concurrently;

final class ReadinessChecksTest extends TestCase
{
    private InMemoryLogger $logger;

    #[\Override]
    protected function setUp(): void
    {
        $this->logger = new InMemoryLogger();
    }

    /**
     * Runs the event loop for $seconds from the test's {main} context.
     */
    private static function wait(float $seconds): void
    {
        $suspension = EventLoop::getSuspension();
        EventLoop::delay($seconds, static function () use ($suspension): void {
            $suspension->resume();
        });
        $suspension->suspend();
    }

    public function test_no_checks_is_ready(): void
    {
        self::assertSame([], new ReadinessChecks()->probe($this->logger));
    }

    public function test_a_throwing_check_fails_and_its_message_is_logged(): void
    {
        $checks = new ReadinessChecks();
        $checks->add(new CallbackCheck('db.default', static function (): void {
            throw new RuntimeException('Connection refused');
        }));
        $checks->add(new CallbackCheck('db.reports', static function (): void {}));

        self::assertSame(['db.default'], $checks->probe($this->logger));

        $record = $this->logger->records[0];
        self::assertSame('warning', $record['level']);
        self::assertSame('db.default', $record['context']['check']);
        self::assertSame('Connection refused', $record['context']['message']);
    }

    public function test_an_error_fails_the_check_instead_of_escaping(): void
    {
        $checks = new ReadinessChecks();
        $checks->add(new CallbackCheck('broken', static function (): void {
            throw new Error('Call to undefined method');
        }));

        self::assertSame(['broken'], $checks->probe($this->logger));
    }

    public function test_failed_names_follow_registration_order(): void
    {
        $checks = new ReadinessChecks();

        foreach (['first', 'second', 'third'] as $index => $name) {
            // Finishes in the reverse order of registration.
            $checks->add(new CallbackCheck($name, static function () use ($index): void {
                Timer::delay(0.03 * (3 - $index));

                throw new RuntimeException('down');
            }));
        }

        self::assertSame(['first', 'second', 'third'], $checks->probe($this->logger));
    }

    public function test_a_duplicate_name_is_refused(): void
    {
        $checks = new ReadinessChecks();
        $checks->add(new CallbackCheck('db.default', static function (): void {}));

        $this->expectException(LogicException::class);
        $checks->add(new CallbackCheck('db.default', static function (): void {}));
    }

    public function test_checks_run_concurrently(): void
    {
        $checks = new ReadinessChecks();

        foreach (['a', 'b', 'c'] as $name) {
            $checks->add(new CallbackCheck($name, static function (): void {
                Timer::delay(0.3);
            }));
        }

        $started = hrtime(true);
        self::assertSame([], $checks->probe($this->logger));
        self::assertLessThan(0.6, (hrtime(true) - $started) / 1e9);
    }

    public function test_a_check_that_never_resumes_fails_at_the_deadline_and_the_outcome_is_reused(): void
    {
        $hung = new CallbackCheck('hung', static function (): void {
            EventLoop::getSuspension()->suspend();
        });
        $checks = new ReadinessChecks();
        $checks->add($hung);
        $checks->add(new CallbackCheck('fine', static function (): void {}));

        $started = hrtime(true);
        self::assertSame(['hung'], $checks->probe($this->logger));
        $elapsed = (hrtime(true) - $started) / 1e9;
        self::assertGreaterThanOrEqual(ReadinessChecks::DEADLINE - 0.05, $elapsed);
        self::assertLessThan(ReadinessChecks::DEADLINE + 0.5, $elapsed);

        $started = hrtime(true);
        self::assertSame(['hung'], $checks->probe($this->logger));
        self::assertLessThan(0.1, (hrtime(true) - $started) / 1e9);
        self::assertSame(1, $hung->starts);

        self::assertSame('Readiness check "{check}" did not finish within {deadline} s.', $this->logger->records[0]['message']);
        self::assertSame('hung', $this->logger->records[0]['context']['check']);
    }

    public function test_concurrent_probes_share_one_run(): void
    {
        $check = new CallbackCheck('db.default', static function (): void {
            Timer::delay(0.1);
        });
        $checks = new ReadinessChecks();
        $checks->add($check);

        $outcomes = concurrently([
            fn (): array => $checks->probe($this->logger),
            fn (): array => $checks->probe($this->logger),
            fn (): array => $checks->probe($this->logger),
        ]);

        self::assertSame([[], [], []], $outcomes);
        self::assertSame(1, $check->starts);
    }

    public function test_an_abandoned_check_is_not_started_twice_and_finishes_late_without_resuming_anything(): void
    {
        $before = EventLoop::getIdentifiers();
        $slow = true;
        $check = new CallbackCheck('db.default', static function () use (&$slow): void {
            if ($slow) {
                $slow = false;
                Timer::delay(ReadinessChecks::DEADLINE + 1.5);
            }
        });
        $checks = new ReadinessChecks();
        $checks->add($check);

        self::assertSame(['db.default'], $checks->probe($this->logger));

        // Past the reuse window, while the first run's Fiber is still
        // waiting: the new run fails it without starting a second copy.
        self::wait(ReadinessChecks::REUSE + 0.1);
        $started = hrtime(true);
        self::assertSame(['db.default'], $checks->probe($this->logger));
        self::assertLessThan(0.1, (hrtime(true) - $started) / 1e9);
        self::assertSame(1, $check->starts);

        // The abandoned check returns now. Resuming either probe again
        // would throw out of the event loop here.
        self::wait(0.6);
        self::assertSame($before, EventLoop::getIdentifiers());

        self::wait(ReadinessChecks::REUSE);
        self::assertSame([], $checks->probe($this->logger));
        self::assertSame(2, $check->starts);
    }

    public function test_a_run_leaves_no_watcher_behind(): void
    {
        $before = EventLoop::getIdentifiers();
        $checks = new ReadinessChecks();
        $checks->add(new CallbackCheck('quick', static function (): void {
            Timer::delay(0.01);
        }));
        $checks->add(new CallbackCheck('synchronous', static function (): void {}));

        self::assertSame($before, EventLoop::getIdentifiers());
        self::assertSame([], $checks->probe($this->logger));
        self::assertSame($before, EventLoop::getIdentifiers());
    }
}
