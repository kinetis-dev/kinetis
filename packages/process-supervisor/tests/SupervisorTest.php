<?php

declare(strict_types=1);

namespace Kinetis\ProcessSupervisor\Tests;

use Closure;
use Kinetis\ProcessSupervisor\CannotListenException;
use Kinetis\ProcessSupervisor\DispatchChannel;
use Kinetis\ProcessSupervisor\ServerConfig;
use Kinetis\ProcessSupervisor\Supervisor;
use LogicException;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Revolt\EventLoop;
use RuntimeException;

/**
 * The supervisor over children that fail, serve, crash or refuse to stop
 * on cue. Each test that forks runs the supervisor in a process of its
 * own, which must not have started the Revolt loop; a child that has to
 * stop the supervisor sends `SIGTERM` to its parent, as an orchestrator
 * would.
 */
final class SupervisorTest extends TestCase
{
    private ?string $counter = null;

    #[\Override]
    protected function tearDown(): void
    {
        if ($this->counter !== null) {
            @unlink($this->counter);
        }
    }

    public function test_it_needs_at_least_one_process(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('at least one process, got 0');

        new Supervisor(0, 1.0, static fn (): int => 0);
    }

    /**
     * A child forked after the loop exists would share the parent's
     * driver and everything it watches, so the supervisor refuses to
     * fork at all.
     */
    public function test_it_refuses_to_fork_once_the_event_loop_exists(): void
    {
        EventLoop::getDriver();
        $listener = Supervisor::listen(new ServerConfig(host: '127.0.0.1', port: 0));
        $forked = false;

        $supervisor = new Supervisor(1, 1.0, static function () use (&$forked): int {
            $forked = true;

            return 0;
        }, false);

        try {
            $this->expectException(LogicException::class);
            $this->expectExceptionMessage('event loop was started before the supervisor forked');
            $supervisor->run($listener);
        } finally {
            self::assertFalse($forked);
        }
    }

    public function test_it_binds_the_configured_address(): void
    {
        $listener = Supervisor::listen(new ServerConfig(host: '127.0.0.1', port: 0));

        self::assertMatchesRegularExpression('/^127\.0\.0\.1:\d+$/', (string) stream_socket_get_name($listener, false));
    }

    public function test_an_address_it_cannot_bind_is_refused_with_the_reason(): void
    {
        // TEST-NET-1: no interface of this host holds it.
        $this->expectException(CannotListenException::class);
        $this->expectExceptionMessageMatches('~^Could not listen on tcp://192\.0\.2\.1:0: .+ \(\d+\)$~');

        Supervisor::listen(new ServerConfig(host: '192.0.2.1', port: 0));
    }

    /**
     * The warm-up runs before the check that guards the fork, so a
     * classmap script that starts the loop is refused, and nothing has
     * forked when it runs.
     */
    public function test_the_opcache_warm_up_runs_before_the_fork_is_guarded(): void
    {
        EventLoop::getDriver();
        $listener = Supervisor::listen(new ServerConfig(host: '127.0.0.1', port: 0));
        $log = (string) tempnam(sys_get_temp_dir(), 'kinetis-supervisor-');
        $previous = (string) ini_set('error_log', $log);

        try {
            (new Supervisor(1, 1.0, static fn (): int => 0, false))->run($listener);
            self::fail('The supervisor forked with the loop running.');
        } catch (LogicException) {
            self::assertStringContainsString(
                'Skipped loading classes before the fork: APP_OPCACHE_WARMUP is off.',
                (string) file_get_contents($log),
            );
        } finally {
            ini_set('error_log', $previous);
            @unlink($log);
        }
    }

    /**
     * A restarted child does not run the warm-up again.
     */
    #[RunInSeparateProcess]
    public function test_the_opcache_warm_up_runs_once_across_restarts(): void
    {
        $generations = $this->generations();

        [$exit, $log] = self::supervise(static function (mixed $socket, Closure $ready) use ($generations): int {
            if ($generations() === 1) {
                return 1;
            }

            $ready();

            return self::serveUntilStopped();
        }, 1.0, opcacheWarmup: false);

        self::assertSame(0, $exit, $log);
        self::assertStringContainsString('exited with code 1 before it was ready; restarting in 0.5 s.', $log);
        self::assertSame(1, substr_count($log, 'Skipped loading classes before the fork: APP_OPCACHE_WARMUP is off.'), $log);
    }

    /**
     * A child that never becomes ready is restarted with a growing delay
     * until five have failed in a row; then the supervisor stops with a
     * failure, so an orchestrator sees a container that cannot boot.
     */
    #[RunInSeparateProcess]
    public function test_a_slot_that_fails_to_boot_five_times_in_a_row_stops_the_supervisor_with_a_failure(): void
    {
        [$exit, $log] = self::supervise(static fn (): int => 1, 1.0);

        self::assertSame(1, $exit, $log);
        self::assertSame(4, preg_match_all('/exited with code 1 before it was ready; restarting in (\d+\.\d) s/', $log, $delays));
        self::assertSame(['0.5', '1.0', '2.0', '4.0'], $delays[1]);
        self::assertMatchesRegularExpression('/exited with code 1 before it was ready, 5 times in a row; stopping\./', $log);
    }

    /**
     * Backoff counts from readiness, not from the fork: a child that
     * spends longer than the healthy lifetime failing to boot is still a
     * boot failure, restarted after a delay rather than at once.
     */
    #[RunInSeparateProcess]
    public function test_a_slow_boot_failure_is_restarted_after_a_delay(): void
    {
        $generations = $this->generations();

        [$exit, $log] = self::supervise(static function () use ($generations): int {
            if ($generations() === 1) {
                usleep(5_500_000);

                return 1;
            }

            // The restarted child is still booting when the stop comes.
            posix_kill(posix_getppid(), \SIGTERM);
            usleep(10_000_000);

            return 1;
        }, 1.0);

        self::assertMatchesRegularExpression('/exited with code 1 before it was ready; restarting in 0\.5 s\./', $log);
        self::assertSame(1, preg_match_all('/exited with/', $log), $log);
        self::assertSame(0, $exit, 'a booting child stops on SIGTERM without being killed');
    }

    /**
     * A child that dies soon after it reported ready served, so it is no
     * boot failure, but it is restarted after a delay all the same; its
     * status names the signal that ended it.
     */
    #[RunInSeparateProcess]
    public function test_a_child_that_crashes_soon_after_serving_is_restarted_after_a_delay(): void
    {
        $generations = $this->generations();

        [$exit, $log] = self::supervise(static function (mixed $socket, Closure $ready) use ($generations): int {
            $ready();

            if ($generations() === 1) {
                posix_kill(getmypid(), \SIGKILL);
            }

            return self::serveUntilStopped();
        }, 1.0);

        self::assertSame(0, $exit, $log);
        self::assertMatchesRegularExpression('/exited with signal 9 after serving for 0\.\d s; restarting in 0\.5 s\./', $log);
        self::assertStringNotContainsString('before it was ready', $log);
    }

    #[RunInSeparateProcess]
    public function test_a_shutdown_that_drains_every_child_exits_zero(): void
    {
        [$exit, $log] = self::supervise(static function (mixed $socket, Closure $ready): int {
            $ready();

            return self::serveUntilStopped();
        }, 1.0);

        self::assertSame(0, $exit, $log);
        self::assertStringNotContainsString('exited with', $log);
        self::assertStringNotContainsString('killing it', $log);
    }

    /**
     * A child that asks for a connection is sent the next one the listener
     * accepts, over its channel, and reads what the client wrote.
     */
    #[RunInSeparateProcess]
    public function test_a_child_that_asks_for_a_connection_is_sent_one(): void
    {
        $listener = Supervisor::listen(new ServerConfig(host: '127.0.0.1', port: 0));
        $address = (string) stream_socket_get_name($listener, false);
        $received = $this->counter = (string) tempnam(sys_get_temp_dir(), 'kinetis-received-');

        [$exit, $log] = self::supervise(static function (DispatchChannel $channel, Closure $ready) use ($address, $received): int {
            $ready();
            $client = stream_socket_client('tcp://' . $address);
            fwrite($client, 'ping');

            $timeout = EventLoop::delay(5, static function () use ($channel): void {
                $channel->abortAccept(new RuntimeException('Nothing was dispatched.'));
            });

            try {
                $connection = $channel->accept();
                file_put_contents($received, $connection === null ? '' : (string) fread($connection, 4));

                if ($connection !== null) {
                    fclose($connection);
                }
            } catch (RuntimeException) {
                // Nothing was dispatched; the empty file fails the test.
            } finally {
                EventLoop::cancel($timeout);
            }

            fclose($client);
            $channel->close();

            return self::serveUntilStopped();
        }, 1.0, $listener);

        self::assertSame(0, $exit, $log);
        self::assertSame('ping', file_get_contents($received), $log);
    }

    /**
     * A child still running SHUTDOWN_GRACE seconds after the shutdown
     * timeout is killed, and the supervisor's exit status says so.
     */
    #[RunInSeparateProcess]
    public function test_a_shutdown_that_has_to_kill_a_child_exits_non_zero(): void
    {
        [$exit, $log] = self::supervise(static function (mixed $socket, Closure $ready): int {
            pcntl_signal(\SIGTERM, \SIG_IGN);
            $ready();
            posix_kill(posix_getppid(), \SIGTERM);

            while (true) {
                usleep(20_000);
            }
        }, 0.0);

        self::assertSame(1, $exit, $log);
        self::assertMatchesRegularExpression('/Server process \d+ did not exit in time; killing it\./', $log);
    }

    /**
     * Runs a one-slot supervisor over $child in this process, with the
     * error log captured and, unless $opcacheWarmup, no warm-up of this
     * suite's classmap.
     *
     * @param Closure(DispatchChannel, Closure(): void): int $child
     * @param resource|null $listener a bound listener, or null for one on a free port
     *
     * @return array{int, string} the exit code and the error log
     */
    private static function supervise(Closure $child, float $shutdownTimeout, $listener = null, bool $opcacheWarmup = false): array
    {
        $log = (string) tempnam(sys_get_temp_dir(), 'kinetis-supervisor-');
        ini_set('error_log', $log);

        try {
            $exit = (new Supervisor(1, $shutdownTimeout, $child, $opcacheWarmup))
                ->run($listener ?? Supervisor::listen(new ServerConfig(host: '127.0.0.1', port: 0)));

            return [$exit, (string) file_get_contents($log)];
        } finally {
            @unlink($log);
        }
    }

    /**
     * Each call, from whichever forked child makes it, returns the next
     * generation number, starting at 1: the children of one slot run one
     * after another.
     *
     * @return Closure(): int
     */
    private function generations(): Closure
    {
        $counter = $this->counter = (string) tempnam(sys_get_temp_dir(), 'kinetis-generation-');

        return static function () use ($counter): int {
            file_put_contents($counter, 'x', \FILE_APPEND);
            clearstatcache(true, $counter);

            return (int) filesize($counter);
        };
    }

    /**
     * Asks the supervisor to stop, then serves until its `SIGTERM`
     * arrives, and drains.
     */
    private static function serveUntilStopped(): int
    {
        $stopping = false;
        pcntl_signal(\SIGTERM, static function () use (&$stopping): void {
            $stopping = true;
        });
        posix_kill(posix_getppid(), \SIGTERM);

        while (!$stopping) {
            usleep(20_000);
        }

        return 0;
    }
}
