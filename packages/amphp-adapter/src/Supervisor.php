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
 * `SIGTERM` or `SIGINT` closes the listener, forwards `SIGTERM` to them
 * and waits.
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
 * A child reports once that it is serving, after its application has
 * booted and warmed, by calling the readiness callback it is handed,
 * which writes one byte to a socket pair the parent reads. A child that
 * exits before it reports is a boot failure. A child that dies while the
 * parent is running is restarted: at once when it had served for
 * {@see HEALTHY_LIFETIME} seconds, otherwise after a delay that doubles
 * up to {@see MAX_BACKOFF} seconds, so a child that fails, at boot or
 * soon after, does not spin. {@see MAX_BOOT_FAILURES} boot failures in
 * a row in one slot stop every child, and {@see run()} returns `1`, so
 * an orchestrator sees a process that cannot boot rather than a parent
 * that stays alive restarting it.
 */
final class Supervisor
{
    public const float MAX_BACKOFF = 10.0;

    /** Boot failures in a row in one slot after which the supervisor stops. */
    public const int MAX_BOOT_FAILURES = 5;

    /** A child that served at least this long restarts without delay. */
    private const float HEALTHY_LIFETIME = 5.0;

    /** Added to the shutdown timeout before a child is killed. */
    private const float SHUTDOWN_GRACE = 5.0;

    private const int POLL_MICROSECONDS = 50_000;

    private const int LISTEN_BACKLOG = 1024;

    /** @var array<int, int> pid => slot */
    private array $children = [];

    /** @var array<int, resource> slot => the read end of its readiness pair */
    private array $readiness = [];

    /** @var array<int, float> slot => the time its child reported ready */
    private array $readyAt = [];

    /** @var array<int, int> slot => boot failures in a row */
    private array $bootFailures = [];

    /** @var array<int, float> slot => restart time */
    private array $restartAt = [];

    /** @var array<int, float> slot => current delay */
    private array $backoff = [];

    private ?int $stopSignal = null;

    private bool $crashLooping = false;

    /**
     * @param Closure(resource, Closure(): void): int $child runs in each
     *     child process with the listening socket and the readiness
     *     callback, which it calls once it serves; returns its exit code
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
        // stream_socket_accept() applies tcp_nodelay to every connection
        // it accepts. Without it, a response written in two parts waits
        // for the client's delayed ACK.
        $context = stream_context_create(['socket' => ['backlog' => self::LISTEN_BACKLOG, 'tcp_nodelay' => true]]);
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
     * `SIGINT`, or until a slot fails to boot {@see MAX_BOOT_FAILURES}
     * times in a row. Then it closes $listener, so the kernel refuses new
     * connections instead of queueing them for nobody, stops every child
     * and returns once each has exited.
     *
     * Returns `0` after a stop signal when every child drained, and `1`
     * when a child had to be killed or the supervisor stopped on boot
     * failures.
     *
     * @param resource $listener
     */
    public function run($listener): int
    {
        self::assertNoEventLoopYet();
        PhpSettings::warn();

        pcntl_async_signals(true);

        foreach ([\SIGTERM, \SIGINT] as $signal) {
            pcntl_signal($signal, function (int $signal): void {
                $this->stopSignal ??= $signal;
            });
        }

        for ($slot = 0; $slot < $this->processes; $slot++) {
            $this->spawn($slot, $listener);
        }

        while ($this->stopSignal === null && !$this->crashLooping) {
            $this->collectReadiness();
            $this->reap();
            $this->restartDue($listener);

            // The supervisor has no event loop; it waits between polls.
            // @phpstan-ignore kinetis.blockingCall
            usleep(self::POLL_MICROSECONDS);
        }

        fclose($listener);
        $killed = $this->stopChildren();

        return $killed || $this->crashLooping ? 1 : 0;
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
        $pair = stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        $pid = $pair === false ? -1 : pcntl_fork();

        if ($pid === -1) {
            if ($pair !== false) {
                fclose($pair[0]);
                fclose($pair[1]);
            }

            error_log("Could not fork server process {$slot}; retrying.");
            $this->restartAt[$slot] = microtime(true) + $this->nextBackoff($slot);

            return;
        }

        [$read, $write] = $pair;

        if ($pid === 0) {
            fclose($read);
            $this->runChild($listener, $write);
        }

        fclose($write);
        stream_set_blocking($read, false);
        $this->children[$pid] = $slot;
        $this->readiness[$slot] = $read;
        unset($this->readyAt[$slot], $this->restartAt[$slot]);
    }

    /**
     * @param resource $listener
     * @param resource $readiness
     */
    private function runChild($listener, $readiness): never
    {
        // The parent's handlers only set a flag; a child's own server
        // installs its handlers on the event loop.
        pcntl_signal(\SIGTERM, \SIG_DFL);
        pcntl_signal(\SIGINT, \SIG_DFL);

        // The read ends of the other slots' pairs are the parent's.
        foreach ($this->readiness as $pipe) {
            fclose($pipe);
        }

        $this->readiness = [];

        $ready = static function () use ($readiness): void {
            if (is_resource($readiness)) {
                fwrite($readiness, '1');
                fclose($readiness);
            }
        };

        $code = 1;

        try {
            $code = ($this->child)($listener, $ready);
        } catch (Throwable $e) {
            error_log(sprintf('Server process failed: %s: %s', $e::class, $e->getMessage()));
        }

        // A forked child must not return into the parent's loop.
        // @phpstan-ignore kinetis.exit
        exit($code);
    }

    /**
     * Records each child that has reported ready since the last poll. A
     * pair whose child exited without writing ends here as well.
     */
    private function collectReadiness(): void
    {
        foreach ($this->readiness as $slot => $pipe) {
            $byte = fread($pipe, 1);

            if ($byte !== false && $byte !== '') {
                $this->readyAt[$slot] = microtime(true);
                $this->bootFailures[$slot] = 0;
            } elseif (!feof($pipe)) {
                continue;
            }

            fclose($pipe);
            unset($this->readiness[$slot]);
        }
    }

    private function reap(): void
    {
        while (($pid = pcntl_wait($status, \WNOHANG)) > 0) {
            $slot = $this->children[$pid] ?? null;

            if ($slot === null) {
                continue;
            }

            unset($this->children[$pid]);

            // A child that reported ready and exited within one poll.
            $this->collectReadiness();

            if (isset($this->readiness[$slot])) {
                fclose($this->readiness[$slot]);
                unset($this->readiness[$slot]);
            }

            $readyAt = $this->readyAt[$slot] ?? null;

            if ($readyAt === null) {
                $this->bootFailed($pid, $slot, $status);

                continue;
            }

            $served = microtime(true) - $readyAt;
            $delay = 0.0;

            if ($served >= self::HEALTHY_LIFETIME) {
                $this->backoff[$slot] = 0.0;
            } else {
                $delay = $this->nextBackoff($slot);
            }

            error_log(sprintf(
                'Server process %d (slot %d) exited with %s after serving for %.1f s; restarting in %.1f s.',
                $pid,
                $slot,
                self::describe($status),
                $served,
                $delay,
            ));

            $this->restartAt[$slot] = microtime(true) + $delay;
        }
    }

    private function bootFailed(int $pid, int $slot, int $status): void
    {
        $failures = $this->bootFailures[$slot] = ($this->bootFailures[$slot] ?? 0) + 1;

        if ($failures >= self::MAX_BOOT_FAILURES) {
            error_log(sprintf(
                'Server process %d (slot %d) exited with %s before it was ready, %d times in a row; stopping.',
                $pid,
                $slot,
                self::describe($status),
                $failures,
            ));
            $this->crashLooping = true;

            return;
        }

        $delay = $this->nextBackoff($slot);

        error_log(sprintf(
            'Server process %d (slot %d) exited with %s before it was ready; restarting in %.1f s.',
            $pid,
            $slot,
            self::describe($status),
            $delay,
        ));

        $this->restartAt[$slot] = microtime(true) + $delay;
    }

    /**
     * @param resource $listener
     */
    private function restartDue($listener): void
    {
        $now = microtime(true);

        foreach ($this->restartAt as $slot => $at) {
            if ($at <= $now && $this->stopSignal === null && !$this->crashLooping) {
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
     *
     * @return bool whether a child had to be killed
     */
    private function stopChildren(): bool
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

        $killed = $this->children !== [];

        foreach (array_keys($this->children) as $pid) {
            error_log("Server process {$pid} did not exit in time; killing it.");
            posix_kill($pid, \SIGKILL);
            pcntl_waitpid($pid, $status);
        }

        foreach ($this->readiness as $pipe) {
            fclose($pipe);
        }

        $this->children = [];
        $this->readiness = [];

        return $killed;
    }

    private static function describe(int $status): string
    {
        if (pcntl_wifsignaled($status)) {
            return 'signal ' . pcntl_wtermsig($status);
        }

        return 'code ' . pcntl_wexitstatus($status);
    }
}
