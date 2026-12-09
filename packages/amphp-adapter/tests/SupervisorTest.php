<?php

declare(strict_types=1);

namespace Kinetis\AmphpAdapter\Tests;

use Kinetis\AmphpAdapter\ServerConfig;
use Kinetis\AmphpAdapter\Supervisor;
use Kinetis\AmphpAdapter\Tests\Support\ServerProcess;
use LogicException;
use PHPUnit\Framework\TestCase;
use Revolt\EventLoop;

/**
 * The supervisor in-process where nothing forks, and otherwise as a real
 * process over children that fail, serve or refuse to stop on cue
 * (tests/Fixtures/supervise.php).
 */
final class SupervisorTest extends TestCase
{
    private const string SUPERVISE = __DIR__ . '/Fixtures/supervise.php';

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
        });

        try {
            $this->expectException(LogicException::class);
            $this->expectExceptionMessage('event loop was started before the supervisor forked');
            $supervisor->run($listener);
        } finally {
            self::assertFalse($forked);
            self::assertSame([], $supervisor->childPids());
        }
    }

    public function test_it_binds_the_configured_address(): void
    {
        $listener = Supervisor::listen(new ServerConfig(host: '127.0.0.1', port: 0));

        self::assertMatchesRegularExpression('/^127\.0\.0\.1:\d+$/', (string) stream_socket_get_name($listener, false));
    }

    /**
     * A child that never becomes ready is restarted with a growing delay
     * until five have failed in a row; then the supervisor stops with a
     * failure, so an orchestrator sees a container that cannot boot.
     */
    public function test_a_slot_that_fails_to_boot_five_times_in_a_row_stops_the_supervisor_with_a_failure(): void
    {
        $supervisor = ServerProcess::launch(self::SUPERVISE, ['SUPERVISE_CHILD' => 'fail', 'SUPERVISE_SHUTDOWN_TIMEOUT' => '1']);

        try {
            $exit = $supervisor->waitForExit(20.0);
            $output = $supervisor->output();
        } finally {
            $supervisor->stop();
        }

        self::assertSame(1, $exit, $output);
        self::assertSame(4, preg_match_all('/exited with code 1 before it was ready; restarting in (\d+\.\d) s/', $output, $delays));
        self::assertSame(['0.5', '1.0', '2.0', '4.0'], $delays[1]);
        self::assertMatchesRegularExpression('/exited with code 1 before it was ready, 5 times in a row; stopping\./', $output);
    }

    /**
     * Backoff counts from readiness, not from the fork: a child that
     * spends longer than the healthy lifetime failing to boot is still a
     * boot failure, restarted after a delay rather than at once.
     */
    public function test_a_slow_boot_failure_is_restarted_after_a_delay(): void
    {
        $supervisor = ServerProcess::launch(self::SUPERVISE, ['SUPERVISE_CHILD' => 'slow-fail', 'SUPERVISE_SHUTDOWN_TIMEOUT' => '1']);

        try {
            $output = $supervisor->waitForOutput('/exited with/', 15.0);
            $supervisor->signal(\SIGTERM);
            $exit = $supervisor->waitForExit(10.0);
        } finally {
            $supervisor->stop();
        }

        self::assertMatchesRegularExpression('/exited with code 1 before it was ready; restarting in 0\.5 s\./', $output);
        self::assertSame(0, $exit, 'a booting child stops on SIGTERM without being killed');
    }

    public function test_a_shutdown_that_drains_every_child_exits_zero(): void
    {
        $supervisor = ServerProcess::launch(self::SUPERVISE, ['SUPERVISE_CHILD' => 'serve', 'SUPERVISE_SHUTDOWN_TIMEOUT' => '1']);

        try {
            $supervisor->waitForOutput('/ready \d+/', 10.0);
            $supervisor->signal(\SIGTERM);
            $exit = $supervisor->waitForExit(10.0);
        } finally {
            $supervisor->stop();
        }

        self::assertSame(0, $exit, $supervisor->output());
        self::assertStringNotContainsString('killing it', $supervisor->output());
    }

    /**
     * A child still running SHUTDOWN_GRACE seconds after the shutdown
     * timeout is killed, and the supervisor's exit status says so.
     */
    public function test_a_shutdown_that_has_to_kill_a_child_exits_non_zero(): void
    {
        $supervisor = ServerProcess::launch(self::SUPERVISE, ['SUPERVISE_CHILD' => 'ignore-term', 'SUPERVISE_SHUTDOWN_TIMEOUT' => '0']);

        try {
            $supervisor->waitForOutput('/ready \d+/', 10.0);
            $supervisor->signal(\SIGTERM);
            $exit = $supervisor->waitForExit(15.0);
        } finally {
            $supervisor->stop();
        }

        self::assertSame(1, $exit, $supervisor->output());
        self::assertMatchesRegularExpression('/Server process \d+ did not exit in time; killing it\./', $supervisor->output());
    }
}
