<?php

declare(strict_types=1);

namespace Kinetis\ProcessSupervisor;

use Closure;
use LogicException;
use ReflectionProperty;
use Revolt\EventLoop;
use Socket;
use Throwable;

/**
 * The parent process of a Kinetis server runtime. It binds the one
 * listening socket, forks the server processes, hands each connection it accepts
 * to one of them, restarts one that dies, and on `SIGTERM` or `SIGINT`
 * closes the listener, forwards `SIGTERM` to them and waits.
 *
 * Nothing runs in the parent before the fork except the bind and, once,
 * loading the classmap's classes into opcache ({@see OpcacheWarmup}): no
 * event loop, no database connection, no application boot, no
 * telemetry. A child inherits every open descriptor and every piece of
 * state the parent holds, and a loop driver, a connection or an exporter
 * shared by several processes is corrupted by the first one that uses
 * it. {@see run()} refuses to fork once the Revolt loop exists.
 *
 * Only the parent accepts. Each child has a channel to it, a Unix socket
 * pair that lives as long as the child, and asks for one connection at a
 * time from inside its server's `accept()` ({@see DispatchChannel}).
 * The parent accepts only while some child asks, and sends the
 * connection's descriptor to the asking child that holds the fewest
 * open connections ({@see LeastConnections}); the child reports each of
 * them closing. A connection therefore waits in the kernel backlog until
 * a serving child can take it, never in a child that is booting,
 * draining or dead, and a child at `APP_MAX_CONNECTIONS` asks for none.
 * `APP_CORES=1` still forks one child, so a crash is restarted the same
 * way.
 *
 * A child reports once that it is serving, after its application has
 * booted and warmed, by calling the readiness callback it is handed,
 * which writes one byte to its channel. A child that exits before it
 * reports is a boot failure. A child that dies while the parent is
 * running is restarted: at once when it had served for
 * {@see HEALTHY_LIFETIME} seconds, otherwise after a delay that doubles
 * up to {@see MAX_BACKOFF} seconds, so a child that fails, at boot or
 * soon after, does not spin. {@see MAX_BOOT_FAILURES} boot failures in
 * a row in one slot stop every child, and {@see run()} returns `1`, so
 * an orchestrator sees a process that cannot boot rather than a parent
 * that stays alive restarting it.
 *
 * A parent that dies without stopping its children closes their
 * channels. A child finds its own closed while it waits for a connection,
 * at once or the next time it waits, and sends itself `SIGTERM`, so its
 * server drains and exits as on a stop the parent forwarded.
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

    /** @var array<int, resource> slot => the parent's end of its channel */
    private array $channels = [];

    /** @var array<int, Socket> slot => its channel's end, to send descriptors on */
    private array $sockets = [];

    private LeastConnections $dispatch;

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
     * @param Closure(DispatchChannel, Closure(): void): int $child
     *     runs in each child process with the channel its server accepts
     *     connections from and the readiness callback, which it calls
     *     once it serves; returns its exit code
     * @param bool $opcacheWarmup whether {@see run()} loads the classmap's
     *     classes into opcache before the first fork
     */
    public function __construct(
        private readonly int $processes,
        private readonly float $shutdownTimeout,
        private readonly Closure $child,
        private readonly bool $opcacheWarmup = true,
    ) {
        if ($processes < 1) {
            throw new LogicException("A supervisor needs at least one process, got {$processes}.");
        }

        $this->dispatch = new LeastConnections();
    }

    /**
     * Binds the listening socket the parent accepts every connection on.
     *
     * @return resource
     *
     * @throws CannotListenException
     */
    public static function listen(ServerConfig $config)
    {
        // stream_socket_accept() applies tcp_nodelay to every connection
        // it accepts, and the option travels with the descriptor to the
        // child. Without it, a response written in two parts waits for
        // the client's delayed ACK.
        $context = stream_context_create(['socket' => ['backlog' => self::LISTEN_BACKLOG, 'tcp_nodelay' => true]]);
        $socket = @stream_socket_server(
            $config->listenAddress(),
            $errno,
            $errstr,
            STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
            $context,
        );

        if ($socket === false) {
            throw CannotListenException::create($config->listenAddress(), $errstr, $errno);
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
        PhpSettings::warn();
        OpcacheWarmup::run($this->opcacheWarmup);
        // After the warm-up, so a classmap file that starts the loop is
        // refused too.
        self::assertNoEventLoopYet();

        pcntl_async_signals(true);

        foreach ([\SIGTERM, \SIGINT] as $signal) {
            pcntl_signal($signal, function (int $signal): void {
                $this->stopSignal ??= $signal;
            });
        }

        stream_set_blocking($listener, false);

        for ($slot = 0; $slot < $this->processes; $slot++) {
            $this->spawn($slot, $listener);
        }

        while ($this->stopSignal === null && !$this->crashLooping) {
            $this->serve($listener);
            $this->reap();
            $this->restartDue($listener);
        }

        fclose($listener);
        $killed = $this->stopChildren();

        return $killed || $this->crashLooping ? 1 : 0;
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
     * Waits up to {@see POLL_MICROSECONDS} for a child's message or, while
     * a child asks for one, a connection, and handles what arrived.
     *
     * Every connection passes through here, so nothing here may block:
     * the channels and the listener are non-blocking, a descriptor is sent
     * without waiting, and nothing is logged per connection.
     *
     * @param resource $listener
     */
    private function serve($listener): void
    {
        $read = $this->channels;

        if ($this->dispatch->hasWaiting()) {
            $read[-1] = $listener;
        }

        if ($read === []) {
            // Every slot is waiting to restart.
            // @phpstan-ignore kinetis.blockingCall
            usleep(self::POLL_MICROSECONDS);

            return;
        }

        $write = $except = null;

        // A signal interrupts the wait; the caller's loop sees its flag.
        $ready = @stream_select($read, $write, $except, 0, self::POLL_MICROSECONDS);

        if ($ready === false || $ready === 0) {
            return;
        }

        foreach (array_keys($read) as $slot) {
            if ($slot !== -1) {
                $this->receive($slot);
            }
        }

        if (isset($read[-1])) {
            $this->dispatch($listener);
        }
    }

    /**
     * Applies what $slot's child wrote. A channel at its end, from a child
     * that exited or closed it, is closed here, and the child's slot holds
     * no connections until it is restarted.
     */
    private function receive(int $slot): void
    {
        // @phpstan-ignore offsetAccess.notFound (a slot is read only while its channel is open)
        $channel = $this->channels[$slot];
        $bytes = fread($channel, 4096);

        if ($bytes === false || $bytes === '') {
            if (feof($channel)) {
                $this->closeChannel($slot);
            }

            return;
        }

        if (str_contains($bytes, DispatchChannel::READY)) {
            $this->readyAt[$slot] = microtime(true);
            $this->bootFailures[$slot] = 0;
        }

        for ($closed = substr_count($bytes, DispatchChannel::CLOSED); $closed > 0; $closed--) {
            $this->dispatch->closed($slot);
        }

        if (str_contains($bytes, DispatchChannel::WANT)) {
            $this->dispatch->want($slot);
        }
    }

    /**
     * Accepts a connection for each asking child, and sends each to the
     * asking child with the fewest open connections. A child that cannot
     * be sent one (it has just died) is passed over for the next.
     *
     * @param resource $listener
     */
    private function dispatch($listener): void
    {
        while ($this->dispatch->hasWaiting() && ($connection = @stream_socket_accept($listener, 0)) !== false) {
            $message = [
                'iov' => [DispatchChannel::CONNECTION],
                'control' => [['level' => \SOL_SOCKET, 'type' => \SCM_RIGHTS, 'data' => [$connection]]],
            ];

            foreach ($this->dispatch->candidates() as $slot) {
                // @phpstan-ignore offsetAccess.notFound (a candidate is a slot with an open channel and its socket)
                if (@socket_sendmsg($this->sockets[$slot], $message, \MSG_DONTWAIT) === 1) {
                    $this->dispatch->dispatched($slot);

                    break;
                }

                // Sending fails only to a child that has exited.
                $this->dispatch->remove($slot);
            }

            // The child holds its own copy now; with no child left to
            // take it, this closes the connection.
            fclose($connection);
        }
    }

    /**
     * @param resource $listener
     */
    private function spawn(int $slot, $listener): void
    {
        /** @var array{resource, resource}|false $pair */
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

        [$parent, $child] = $pair;

        if ($pid === 0) {
            fclose($parent);
            $this->runChild($listener, $child);
        }

        fclose($child);
        stream_set_blocking($parent, false);
        $socket = socket_import_stream($parent);

        if ($socket === false) {
            throw new LogicException('A stream socket pair could not be imported as a socket.');
        }

        $this->children[$pid] = $slot;
        $this->channels[$slot] = $parent;
        $this->sockets[$slot] = $socket;
        unset($this->readyAt[$slot], $this->restartAt[$slot]);
    }

    /**
     * @param resource $listener
     * @param resource $channel
     */
    private function runChild($listener, $channel): never
    {
        // The parent's handlers only set a flag; a child's own server
        // installs its handlers on the event loop.
        pcntl_signal(\SIGTERM, \SIG_DFL);
        pcntl_signal(\SIGINT, \SIG_DFL);

        // The listener and the other slots' channels are the parent's.
        fclose($listener);

        foreach (array_keys($this->channels) as $slot) {
            $this->closeChannel($slot);
        }

        $reported = false;
        $ready = static function () use ($channel, &$reported): void {
            if (!$reported && is_resource($channel)) {
                $reported = true;
                fwrite($channel, DispatchChannel::READY);
            }
        };

        $code = 1;

        try {
            // A child whose supervisor is gone stops the way the
            // supervisor would have stopped it: its own SIGTERM starts the
            // server's drain, which a stop already under way ignores.
            $code = ($this->child)(
                new DispatchChannel($channel, static function (): void {
                    posix_kill(posix_getpid(), \SIGTERM);
                }),
                $ready,
            );
        } catch (Throwable $e) {
            error_log(sprintf('Server process failed: %s: %s', $e::class, $e->getMessage()));
        }

        // A forked child must not return into the parent's loop.
        // @phpstan-ignore kinetis.exit
        exit($code);
    }

    private function closeChannel(int $slot): void
    {
        // An imported socket keeps its stream open until it is released.
        unset($this->sockets[$slot]);
        // @phpstan-ignore offsetAccess.notFound (callers close an open channel)
        fclose($this->channels[$slot]);
        unset($this->channels[$slot]);
        $this->dispatch->remove($slot);
    }

    private function reap(): void
    {
        while (($pid = pcntl_wait($status, \WNOHANG)) > 0) {
            /** @var int $status pcntl_wait() wrote it */
            $slot = $this->children[$pid] ?? null;

            if ($slot === null) {
                continue;
            }

            unset($this->children[$pid]);

            if (isset($this->channels[$slot])) {
                // A child that reported ready and exited within one poll.
                $this->receive($slot);

                if (isset($this->channels[$slot])) {
                    $this->closeChannel($slot);
                }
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

        foreach (array_keys($this->channels) as $slot) {
            $this->closeChannel($slot);
        }

        $this->children = [];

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
