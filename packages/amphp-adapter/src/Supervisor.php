<?php

declare(strict_types=1);

namespace Kinetis\AmphpAdapter;

use Closure;
use LogicException;
use ReflectionProperty;
use Revolt\EventLoop;
use RuntimeException;
use Throwable;

/**
 * The parent process of the amphp runtime. It binds the one listening
 * socket, forks the server processes, restarts one that dies, and on
 * `SIGTERM` or `SIGINT` forwards `SIGTERM` to them and waits.
 *
 * Nothing runs in the parent before the fork except the bind: no event
 * loop, no database connection, no application boot, no telemetry. A
 * child inherits every open descriptor and every piece of state the
 * parent holds, and a loop driver, a connection or an exporter shared by
 * several processes is corrupted by the first one that uses it.
 * {@see run()} refuses to fork once the Revolt loop exists.
 *
 * Every child accepts from the socket bound here, so a connection waits
 * in one kernel backlog until any serving child takes it, never in the
 * backlog of a child that is booting, draining or dead. `APP_CORES=1`
 * still forks one child, so a crash is restarted the same way.
 *
 * A child that dies while the parent is running is restarted: at once
 * when it had served for a while, otherwise after a delay that doubles
 * up to {@see MAX_BACKOFF} seconds, so a child that fails at boot does
 * not spin.
 */
final class Supervisor
{
    public const float MAX_BACKOFF = 10.0;

    /** A child that served at least this long restarts without delay. */
    private const float HEALTHY_LIFETIME = 5.0;

    /** Added to the shutdown timeout before a child is killed. */
    private const float SHUTDOWN_GRACE = 5.0;

    private const int POLL_MICROSECONDS = 50_000;

    private const int LISTEN_BACKLOG = 1024;

    /** @var array<int, int> pid => slot */
    private array $children = [];

    /** @var array<int, float> slot => start time */
    private array $startedAt = [];

    /** @var array<int, float> slot => restart time */
    private array $restartAt = [];

    /** @var array<int, float> slot => current delay */
    private array $backoff = [];

    private ?int $stopSignal = null;

    /**
     * @param Closure(resource): int $child runs in each child process with
     *     the listening socket and returns its exit code
     */
    public function __construct(
        private readonly int $processes,
        private readonly float $shutdownTimeout,
        private readonly Closure $child,
    ) {
        if ($processes < 1) {
            throw new LogicException("A supervisor needs at least one process, got {$processes}.");
        }
    }

    /**
     * Binds the listening socket every child serves from.
     *
     * @return resource
     */
    public static function listen(ServerConfig $config)
    {
        $context = stream_context_create(['socket' => ['backlog' => self::LISTEN_BACKLOG]]);
        $socket = @stream_socket_server(
            $config->listenAddress(),
            $errno,
            $errstr,
            STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
            $context,
        );

        if ($socket === false) {
            throw new RuntimeException("Could not listen on {$config->listenAddress()}: {$errstr} ({$errno})");
        }

        return $socket;
    }

    /**
     * Forks the children and supervises them until `SIGTERM` or
     * `SIGINT`, then returns once every child has exited.
     *
     * @param resource $listener
     */
    public function run($listener): int
    {
        self::assertNoEventLoopYet();

        pcntl_async_signals(true);

        foreach ([\SIGTERM, \SIGINT] as $signal) {
            pcntl_signal($signal, function (int $signal): void {
                $this->stopSignal ??= $signal;
            });
        }

        for ($slot = 0; $slot < $this->processes; $slot++) {
            $this->spawn($slot, $listener);
        }

        while ($this->stopSignal === null) {
            $this->reap();
            $this->restartDue($listener);

            // The supervisor has no event loop; it waits between polls.
            // @phpstan-ignore kinetis.blockingCall
            usleep(self::POLL_MICROSECONDS);
        }

        $this->stopChildren();

        return 0;
    }

    /** @return list<int> the pids of the children running now */
    public function childPids(): array
    {
        return array_keys($this->children);
    }

    /**
     * Forking after the Revolt loop exists would hand every child the
     * same driver, the same watchers and whatever they hold open.
     */
    private static function assertNoEventLoopYet(): void
    {
        if (class_exists(EventLoop::class, false) && (new ReflectionProperty(EventLoop::class, 'driver'))->isInitialized()) {
            throw new LogicException(
                'The Revolt event loop was started before the supervisor forked; '
                . 'nothing may use the loop, a database connection or telemetry before the fork.',
            );
        }
    }

    /**
     * @param resource $listener
     */
    private function spawn(int $slot, $listener): void
    {
        $pid = pcntl_fork();

        if ($pid === -1) {
            error_log("Could not fork server process {$slot}; retrying.");
            $this->restartAt[$slot] = microtime(true) + $this->nextBackoff($slot);

            return;
        }

        if ($pid === 0) {
            $this->runChild($listener);
        }

        $this->children[$pid] = $slot;
        $this->startedAt[$slot] = microtime(true);
        unset($this->restartAt[$slot]);
    }

    /**
     * @param resource $listener
     */
    private function runChild($listener): never
    {
        // The parent's handlers only set a flag; a child's own server
        // installs its handlers on the event loop.
        pcntl_signal(\SIGTERM, \SIG_DFL);
        pcntl_signal(\SIGINT, \SIG_DFL);

        $code = 1;

        try {
            $code = ($this->child)($listener);
        } catch (Throwable $e) {
            error_log(sprintf('Server process failed: %s: %s', $e::class, $e->getMessage()));
        }

        // A forked child must not return into the parent's loop.
        // @phpstan-ignore kinetis.exit
        exit($code);
    }

    private function reap(): void
    {
        while (($pid = pcntl_wait($status, \WNOHANG)) > 0) {
            $slot = $this->children[$pid] ?? null;

            if ($slot === null) {
                continue;
            }

            unset($this->children[$pid]);

            $lived = microtime(true) - ($this->startedAt[$slot] ?? microtime(true));
            $delay = $lived >= self::HEALTHY_LIFETIME ? 0.0 : $this->nextBackoff($slot);

            if ($lived >= self::HEALTHY_LIFETIME) {
                $this->backoff[$slot] = 0.0;
            }

            error_log(sprintf(
                'Server process %d (slot %d) exited with %s after %.1f s; restarting in %.1f s.',
                $pid,
                $slot,
                self::describe($status),
                $lived,
                $delay,
            ));

            $this->restartAt[$slot] = microtime(true) + $delay;
        }
    }

    /**
     * @param resource $listener
     */
    private function restartDue($listener): void
    {
        $now = microtime(true);

        foreach ($this->restartAt as $slot => $at) {
            if ($at <= $now && $this->stopSignal === null) {
                $this->spawn($slot, $listener);
            }
        }
    }

    private function nextBackoff(int $slot): float
    {
        $delay = min(self::MAX_BACKOFF, max(0.5, ($this->backoff[$slot] ?? 0.0) * 2));
        $this->backoff[$slot] = $delay;

        return $delay;
    }

    /**
     * Sends `SIGTERM` to every child and waits for them: each drains for
     * up to the shutdown timeout, and one still running a few seconds
     * after that is killed.
     */
    private function stopChildren(): void
    {
        foreach (array_keys($this->children) as $pid) {
            posix_kill($pid, \SIGTERM);
        }

        $deadline = microtime(true) + $this->shutdownTimeout + self::SHUTDOWN_GRACE;

        while ($this->children !== [] && microtime(true) < $deadline) {
            while (($pid = pcntl_wait($status, \WNOHANG)) > 0) {
                unset($this->children[$pid]);
            }

            if ($this->children !== []) {
                // @phpstan-ignore kinetis.blockingCall
                usleep(self::POLL_MICROSECONDS);
            }
        }

        foreach (array_keys($this->children) as $pid) {
            error_log("Server process {$pid} did not exit in time; killing it.");
            posix_kill($pid, \SIGKILL);
            pcntl_waitpid($pid, $status);
        }

        $this->children = [];
    }

    private static function describe(int $status): string
    {
        if (pcntl_wifsignaled($status)) {
            return 'signal ' . pcntl_wtermsig($status);
        }

        return 'code ' . pcntl_wexitstatus($status);
    }
}
