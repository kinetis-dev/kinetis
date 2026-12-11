<?php

declare(strict_types=1);

namespace Kinetis\AmphpAdapter\Tests;

use Kinetis\AmphpAdapter\Tests\Support\ServerProcess;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The supervisor's dispatch over real server processes and real
 * keep-alive connections: each new connection goes to the process that
 * asks for one and holds the fewest, so connections spread evenly
 * whatever order the processes wake in, and a process that lost
 * connections, or replaced one that died, takes the next ones.
 */
final class SupervisorDispatchTest extends TestCase
{
    private const string FIXTURE = __DIR__ . '/Fixtures/dispatch-server.php';

    private ?ServerProcess $server = null;

    /** @var list<resource> */
    private array $connections = [];

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->connections as $connection) {
            if (is_resource($connection)) {
                fclose($connection);
            }
        }

        $this->server?->stop();

        if ($this->server !== null) {
            @unlink($this->server->log);
        }
    }

    public function test_keep_alive_connections_spread_evenly_and_a_process_that_closed_some_takes_the_next(): void
    {
        $server = $this->start(2);

        $byPid = $this->openAll($server, 20);
        self::assertSame([10, 10], array_values(array_map(count(...), $byPid)), 'the first twenty connections are split evenly');

        [$emptied, $kept] = array_keys($byPid);

        foreach ($byPid[$emptied] as $connection) {
            fclose($connection);
        }

        // The process reads each close and reports it before the next
        // connections arrive.
        usleep(300_000);

        $next = $this->openAll($server, 10);
        self::assertSame([$emptied], array_keys($next), "every new connection goes to {$emptied}, which closed its ten; {$kept} still holds ten");
    }

    public function test_a_process_at_its_connection_limit_is_sent_no_more_until_one_closes(): void
    {
        $server = $this->start(2, ['APP_MAX_CONNECTIONS' => '2']);
        $byPid = $this->openAll($server, 4);
        self::assertSame([2, 2], array_values(array_map(count(...), $byPid)));

        $waiting = $this->connect($server);
        self::send($waiting, '/');
        self::assertNull(self::read($waiting, 0.5), 'a fifth connection is answered while both processes hold two');

        $freed = array_key_first($byPid);
        fclose($byPid[$freed][0]);

        self::assertSame($freed, self::read($waiting, 5.0), 'the process that closed a connection answers the waiting one');
    }

    public function test_a_replacement_process_takes_every_new_connection_until_it_holds_as_many_as_the_others(): void
    {
        $server = $this->start(2);
        $byPid = $this->openAll($server, 10);
        self::assertSame([5, 5], array_values(array_map(count(...), $byPid)));

        [$killed, $survivor] = array_keys($byPid);
        posix_kill($killed, \SIGKILL);
        $ready = self::waitForReady($server, 3, 10.0);
        $replacement = (int) end($ready);

        $next = $this->openAll($server, 5);
        self::assertSame([$replacement], array_keys($next), "the replacement takes all five while {$survivor} holds five");
        self::assertCount(5, $next[$replacement]);
    }

    /**
     * A burst arrives faster than the processes ask for connections, so
     * a process that asks again sooner takes more of it, but the spread
     * stays under four fair shares, half the burst. Processes accepting
     * from one shared listener let one process drain most of it.
     *
     * The first full burst a process serves runs while its code is still
     * being loaded and, under opcache, while the tracing JIT compiles its
     * hot paths, and one process can take half of it. The test sends one
     * full burst first, closes it, and measures the next.
     */
    public function test_a_burst_of_connections_spreads_across_eight_processes(): void
    {
        $server = $this->start(8);

        foreach (array_merge(...array_values($this->burst($server, 256))) as $connection) {
            fclose($connection);
        }

        usleep(300_000);
        $counts = array_map(count(...), $this->burst($server, 256));

        self::assertCount(8, $counts, 'every process took part');
        self::assertLessThan(128, max($counts) - min($counts), json_encode(array_values($counts), \JSON_THROW_ON_ERROR));
    }

    public function test_sigterm_lets_a_request_in_flight_on_a_kept_connection_finish(): void
    {
        $server = $this->start(2, ['APP_SHUTDOWN_TIMEOUT' => '5']);
        $this->openAll($server, 4);

        $slow = $this->connect($server);
        self::send($slow, '/slow');
        usleep(200_000);
        $server->signal(\SIGTERM);

        self::assertIsInt(self::read($slow, 5.0), 'the request in flight was answered');
        self::assertSame(0, $server->waitForExit(10.0), $server->output());
    }

    /**
     * Starts the fixture with $cores processes and waits until each has
     * logged that it serves.
     *
     * @param array<string, string> $env
     */
    private function start(int $cores, array $env = []): ServerProcess
    {
        $this->server = ServerProcess::launch(self::FIXTURE, ['APP_CORES' => (string) $cores, ...$env]);
        self::waitForReady($this->server, $cores, 20.0);

        return $this->server;
    }

    /**
     * Waits up to $seconds until $count `ready <pid>` reports are in the
     * log. The processes share the log, so a report can follow another
     * process's unterminated warning on the same line.
     *
     * @return list<string> the pids, in the order they became ready
     */
    private static function waitForReady(ServerProcess $server, int $count, float $seconds): array
    {
        $deadline = microtime(true) + $seconds;

        do {
            if (preg_match_all('/\bready (\d+)$/m', $server->output(), $ready) >= $count) {
                return $ready[1];
            }

            usleep(50_000);
        } while (microtime(true) < $deadline);

        throw new RuntimeException("Fewer than {$count} processes became ready within {$seconds} s:\n" . $server->output());
    }

    /**
     * Opens $count keep-alive connections one after another, each with
     * one request answered.
     *
     * @return array<int, list<resource>> the connections, by the pid that
     *     answered, in the order the pids first answered
     */
    private function openAll(ServerProcess $server, int $count): array
    {
        $byPid = [];

        for ($i = 0; $i < $count; $i++) {
            $connection = $this->connect($server);
            self::send($connection, '/');
            $pid = self::read($connection, 5.0) ?? throw new RuntimeException('A connection was not answered.');
            $byPid[$pid][] = $connection;
        }

        return $byPid;
    }

    /**
     * Opens $count connections at once, then sends a request on each.
     *
     * @return array<int, list<resource>> the connections, by the pid that
     *     answered
     */
    private function burst(ServerProcess $server, int $count): array
    {
        $connections = [];

        for ($i = 0; $i < $count; $i++) {
            $connections[] = $this->connect($server);
        }

        foreach ($connections as $connection) {
            self::send($connection, '/');
        }

        $byPid = [];

        foreach ($connections as $connection) {
            $pid = self::read($connection, 10.0) ?? throw new RuntimeException('A connection was not answered.');
            $byPid[$pid][] = $connection;
        }

        return $byPid;
    }

    /** @return resource */
    private function connect(ServerProcess $server)
    {
        $connection = @stream_socket_client("tcp://{$server->hostPort}", $errno, $errstr, 5.0);

        if ($connection === false) {
            throw new RuntimeException("Could not connect to {$server->hostPort}: {$errstr} ({$errno})");
        }

        $this->connections[] = $connection;

        return $connection;
    }

    /** @param resource $connection */
    private static function send($connection, string $path): void
    {
        fwrite($connection, "GET {$path} HTTP/1.1\r\nHost: localhost\r\n\r\n");
    }

    /**
     * Reads one response and returns the pid that answered it, or null
     * when none arrived within $seconds.
     *
     * @param resource $connection
     */
    private static function read($connection, float $seconds): ?int
    {
        $deadline = microtime(true) + $seconds;
        $response = '';
        stream_set_blocking($connection, false);

        try {
            while (!str_ends_with($response, "\r\n\r\nok")) {
                $read = [$connection];
                $write = $except = null;
                $left = $deadline - microtime(true);

                if ($left <= 0 || stream_select($read, $write, $except, 0, (int) ($left * 1e6)) === 0) {
                    return null;
                }

                $chunk = fread($connection, 4096);

                if ($chunk === '' && feof($connection)) {
                    throw new RuntimeException("The connection closed mid-response: {$response}");
                }

                $response .= $chunk;
            }
        } finally {
            stream_set_blocking($connection, true);
        }

        if (preg_match('/^x-pid: (\d+)\r$/mi', $response, $match) !== 1) {
            throw new RuntimeException("No X-Pid in {$response}");
        }

        return (int) $match[1];
    }
}
