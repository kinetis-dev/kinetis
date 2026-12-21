<?php

declare(strict_types=1);

namespace Kinetis\HttpServer\Tests\Support;

use Kinetis\HttpServer\HttpServerAdapter;
use Kinetis\Testing\FreePort;
use RuntimeException;

/**
 * A real server process: a PHP script that runs the supervisor over a
 * real listening socket, with its output captured to a log file. Ready
 * once the adapter's health path answers, which no process does before
 * its application has booted.
 */
final class ServerProcess
{
    /** @var resource|null */
    private $process;

    private function __construct(
        public readonly string $hostPort,
        public readonly string $log,
    ) {}

    /**
     * @param array<string, string> $env
     * @param bool $ownProcessGroup run the supervisor as the leader of a
     *     process group of its own, so {@see signalGroup()} reaches it and
     *     every server process it forks at once
     */
    public static function start(string $script, array $env = [], float $readyWithin = 30.0, bool $ownProcessGroup = false): self
    {
        $server = self::launch($script, $env, $ownProcessGroup);
        $server->waitUntilReady($readyWithin);

        return $server;
    }

    /**
     * Starts $script without waiting for anything to answer.
     *
     * @param array<string, string> $env
     */
    public static function launch(string $script, array $env = [], bool $ownProcessGroup = false): self
    {
        $port = FreePort::reserve();
        $log = sys_get_temp_dir() . '/kinetis-http-server-' . bin2hex(random_bytes(6)) . '.log';
        $server = new self("127.0.0.1:{$port}", $log);

        // A new session makes this process its group's leader; exec keeps
        // its pid, so the supervisor's pid is the group id.
        $command = $ownProcessGroup
            ? [PHP_BINARY, '-r', 'posix_setsid(); pcntl_exec(PHP_BINARY, [$argv[1]]);', $script]
            : [PHP_BINARY, $script];

        $process = proc_open(
            $command,
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
            $pipes,
            null,
            [...getenv(), 'APP_HOST' => '127.0.0.1', 'APP_PORT' => (string) $port, ...$env],
        );

        if ($process === false) {
            throw new RuntimeException("Could not start {$script}.");
        }

        $server->process = $process;

        return $server;
    }

    public function pid(): int
    {
        $status = $this->process === null ? null : proc_get_status($this->process);

        return $status['pid'] ?? 0;
    }

    public function isRunning(): bool
    {
        return $this->process !== null && proc_get_status($this->process)['running'];
    }

    /** Sends $signal to the supervisor. */
    public function signal(int $signal): void
    {
        if ($this->process !== null) {
            proc_terminate($this->process, $signal);
        }
    }

    /**
     * Sends $signal to every process in the supervisor's group at once,
     * as Ctrl-C or `kill -- -PGID` does. Only for a server started with
     * its own process group.
     */
    public function signalGroup(int $signal): void
    {
        // posix_kill(0) would signal the test's own group.
        $pid = $this->pid();

        if ($pid <= 0 || !posix_kill(-$pid, $signal)) {
            throw new RuntimeException("Could not signal the process group of {$pid}.");
        }
    }

    /**
     * Waits up to $seconds for the supervisor to exit and returns its exit
     * code, or null when it is still running.
     */
    public function waitForExit(float $seconds): ?int
    {
        $deadline = microtime(true) + $seconds;

        while ($this->process !== null && microtime(true) < $deadline) {
            $status = proc_get_status($this->process);

            if (!$status['running']) {
                proc_close($this->process);
                $this->process = null;

                return $status['exitcode'];
            }

            usleep(20_000);
        }

        return null;
    }

    /** SIGTERM, then SIGKILL for whatever is left. */
    public function stop(): void
    {
        if ($this->process === null) {
            return;
        }

        $this->signal(\SIGTERM);

        if ($this->waitForExit(40.0) === null && $this->process !== null) {
            proc_terminate($this->process, \SIGKILL);
            proc_close($this->process);
            $this->process = null;
        }
    }

    public function output(): string
    {
        return is_file($this->log) ? (string) file_get_contents($this->log) : '';
    }

    /**
     * Waits up to $seconds for the output to match $pattern and returns
     * the output then.
     */
    public function waitForOutput(string $pattern, float $seconds): string
    {
        $deadline = microtime(true) + $seconds;

        while (microtime(true) < $deadline) {
            if (preg_match($pattern, $this->output()) === 1) {
                return $this->output();
            }

            usleep(50_000);
        }

        throw new RuntimeException("No output matched {$pattern} within {$seconds} s:\n" . $this->output());
    }

    public function waitUntilReady(float $seconds): void
    {
        $deadline = microtime(true) + $seconds;
        $lastSeen = 'no connection';

        while (microtime(true) < $deadline) {
            if (!$this->isRunning()) {
                throw new RuntimeException("The server exited before it was ready:\n" . $this->output());
            }

            try {
                $response = Wire::request($this->hostPort, 'GET', HttpServerAdapter::HEALTH_PATH);

                if ($response->status === 204) {
                    return;
                }

                $lastSeen = "status {$response->status}";
            } catch (RuntimeException $e) {
                $lastSeen = $e->getMessage();
            }

            usleep(100_000);
        }

        throw new RuntimeException("The server at {$this->hostPort} never became ready ({$lastSeen}):\n" . $this->output());
    }
}
