<?php

declare(strict_types=1);

namespace Kinetis\HttpServer\Tests\Integration;

use Kinetis\HttpServer\Tests\Integration\Support\TestProject;
use Kinetis\HttpServer\Tests\Support\ServerProcess;
use Kinetis\HttpServer\Tests\Support\Wire;
use Kinetis\Runtime\Exception\ClientGoneException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Streamed responses on the runtime, over real sockets: what the client
 * receives and when, what a client that stops reading or leaves does to
 * the emitter, and what a failing emitter leaves on the wire.
 */
final class StreamingTest extends TestCase
{
    private static ?TestProject $project = null;

    private static ?ServerProcess $server = null;

    public static function setUpBeforeClass(): void
    {
        self::$project = TestProject::create();
        self::$server = self::start();
    }

    public static function tearDownAfterClass(): void
    {
        self::$server?->stop();
        self::$server = null;
        self::$project?->remove();
        self::$project = null;
    }

    /**
     * Chunked on a connection kept open; ended by the close on one the
     * client asked to close.
     */
    public function test_a_streamed_body_and_an_event_stream_reach_the_client(): void
    {
        $chunked = self::open(self::server()->hostPort, '/stream', keepAlive: true);
        $wire = '';

        while (!str_ends_with($wire, "0\r\n\r\n")) {
            $wire .= self::read($chunked);
        }

        fclose($chunked);
        $stream = Wire::parse($wire);
        $events = Wire::request(self::server()->hostPort, 'GET', '/events');

        self::assertSame(200, $stream->status);
        self::assertSame(['chunked'], $stream->header('Transfer-Encoding'));
        self::assertSame([], $stream->header('Content-Length'));
        self::assertSame("one\ntwo\nthree\n", $stream->body);
        self::assertSame(['text/event-stream'], $events->header('Content-Type'));
        self::assertSame("data: one\n\nid: 2\ndata: two\n\n", $events->body);
    }

    public function test_the_emitter_runs_on_the_fiber_that_dispatched_the_request(): void
    {
        /** @var array{dispatch: ?int, emitter: ?int, same: bool} $fibers */
        $fibers = json_decode(Wire::request(self::server()->hostPort, 'GET', '/stream/fibers')->body, true, flags: JSON_THROW_ON_ERROR);

        self::assertNotNull($fibers['dispatch']);
        self::assertTrue($fibers['same']);
    }

    /**
     * The status and headers leave before the emitter writes anything,
     * so a client sees the response start while the body is pending.
     */
    public function test_the_head_arrives_before_the_first_write(): void
    {
        $socket = self::open(self::server()->hostPort, '/stream/late');
        $sent = microtime(true);
        $wire = '';

        while (!str_contains($wire, "\r\n\r\n")) {
            $wire .= self::read($socket);
        }

        $headAfter = microtime(true) - $sent;
        $rest = self::readToClose($socket);
        $bodyAfter = microtime(true) - $sent;
        $response = Wire::parse($wire . $rest);

        self::assertLessThan(0.5, $headAfter, 'the head waited for the body');
        self::assertGreaterThan(0.9, $bodyAfter);
        self::assertSame(['yes'], $response->header('X-Late'));
        self::assertSame('late', $response->body);
    }

    /**
     * A source silent for longer than its heartbeat interval gets the
     * heartbeat and stays open.
     */
    public function test_a_silent_event_stream_gets_heartbeats_and_stays_open(): void
    {
        $response = Wire::parse(self::readToClose(self::open(self::server()->hostPort, '/events/silent?silence=2.5&heartbeat=2')));

        self::assertSame("data: before\n\n: ping\n\ndata: after\n\n", $response->body);
    }

    /**
     * A response has no deadline: a streamed body that sends nothing for
     * longer than the idle and body timeouts is still open and still
     * delivers what comes next.
     */
    public function test_a_streamed_body_silent_for_over_30_seconds_stays_open(): void
    {
        $response = Wire::parse(self::readToClose(self::open(self::server()->hostPort, '/events/silent?silence=31.5&heartbeat=120'), 60.0));

        self::assertSame("data: before\n\ndata: after\n\n", $response->body);
    }

    /**
     * A client that reads nothing of a 10 MiB body: the emitter stops at
     * what the pipe, the connection's buffer and the socket hold, and
     * resumes when the client reads, every chunk in order.
     */
    public function test_a_client_that_does_not_read_holds_the_emitter_and_the_order_survives(): void
    {
        $hostPort = self::server()->hostPort;
        $token = bin2hex(random_bytes(8));
        $socket = self::open($hostPort, "/stream/large?mib=10&token={$token}");

        usleep(1_000_000);
        $stalled = self::record($hostPort, $token)['written'];
        usleep(300_000);
        $stillStalled = self::record($hostPort, $token)['written'];

        $wire = self::readToClose($socket);
        $response = Wire::parse($wire);

        self::assertGreaterThan(0, $stalled);
        self::assertLessThan(10 * 1024 * 1024, $stalled, 'the emitter wrote the whole body to a client that read none of it');
        self::assertSame($stalled, $stillStalled, 'the emitter is held, not slowed');
        self::assertSame(10 * 1024 * 1024, strlen($response->body));

        foreach (str_split($response->body, 65_536) as $index => $chunk) {
            if ($chunk !== str_pad((string) ($index * 65_536), 65_536, '.')) {
                self::fail("chunk {$index} arrived out of order");
            }
        }
    }

    /**
     * An emitter that fails after a chunk leaves the connection closed
     * with no chunked terminator: the client can tell the body is
     * incomplete.
     */
    public function test_a_failing_emitter_leaves_a_truncated_body(): void
    {
        $socket = self::open(self::server()->hostPort, '/stream/failing', keepAlive: true);
        $wire = self::readToClose($socket);

        self::assertStringContainsStringIgnoringCase("Transfer-Encoding: chunked\r\n", $wire);
        self::assertStringContainsString("\r\n\r\n3\r\none\r\n", $wire);
        self::assertStringEndsNotWith("0\r\n\r\n", $wire);
        self::assertStringNotContainsString("\r\n0\r\n", $wire);
    }

    /**
     * The client leaves mid-stream. The emitter's next write fails with
     * ClientGoneException, the request scope is released once, nothing
     * is logged at error level, and the request is no longer in flight:
     * SIGTERM finds nothing to wait for.
     */
    public function test_a_client_that_leaves_ends_the_stream_and_releases_it_once(): void
    {
        $server = self::start(['APP_SHUTDOWN_TIMEOUT' => '10']);

        try {
            $token = bin2hex(random_bytes(8));
            $socket = self::open($server->hostPort, "/events/forever?token={$token}");
            $wire = '';

            while (!str_contains($wire, "data: 1\n\n")) {
                $wire .= self::read($socket);
            }

            fclose($socket);

            $record = null;
            $deadline = microtime(true) + 5.0;

            while (microtime(true) < $deadline) {
                $record = self::record($server->hostPort, $token);

                if ($record['ended'] !== null && $record['released'] > 0) {
                    break;
                }

                usleep(50_000);
            }

            usleep(200_000);
            $record = self::record($server->hostPort, $token);

            $signalled = microtime(true);
            $server->signal(\SIGTERM);
            $exit = $server->waitForExit(15.0);
            $exited = microtime(true) - $signalled;
            $output = $server->output();
        } finally {
            $server->stop();
        }

        self::assertSame(ClientGoneException::class, $record['ended']);
        self::assertSame(1, $record['released']);
        self::assertSame(0, $exit);
        self::assertLessThan(5.0, $exited, 'a request was still in flight');
        self::assertStringNotContainsString('did not finish within APP_SHUTDOWN_TIMEOUT', $output);
        self::assertStringContainsString('[info] Client left during a streamed response.', $output);
        self::assertStringNotContainsString('[error]', $output);
        self::assertStringNotContainsString('emitter failed', $output);
    }

    /**
     * @param array<string, string> $env
     */
    private static function start(array $env = []): ServerProcess
    {
        return ServerProcess::start((self::$project ?? throw new RuntimeException('The project is not set up.'))->binary(), [
            'APP_ENV' => 'production',
            'APP_LOCALE' => 'en',
            'APP_LOCALES' => 'en',
            'APP_CORES' => '1',
            ...$env,
        ]);
    }

    private static function server(): ServerProcess
    {
        return self::$server ?? throw new RuntimeException('The server is not running.');
    }

    /**
     * @return array{written: int, ended: ?string, released: int}
     */
    private static function record(string $hostPort, string $token): array
    {
        /** @var array{written: int, ended: ?string, released: int} */
        return json_decode(Wire::request($hostPort, 'GET', "/stream/record?token={$token}")->body, true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * Sends a GET for $target and returns the connection unread.
     *
     * @return resource
     */
    private static function open(string $hostPort, string $target, bool $keepAlive = false)
    {
        $socket = stream_socket_client("tcp://{$hostPort}", $errno, $errstr, 5.0);

        if ($socket === false) {
            throw new RuntimeException("Could not connect: {$errstr}");
        }

        stream_set_timeout($socket, 30);
        Wire::writeAll($socket, $keepAlive
            ? "GET {$target} HTTP/1.1\r\nHost: {$hostPort}\r\n\r\n"
            : Wire::raw($hostPort, 'GET', $target));

        return $socket;
    }

    /**
     * @param resource $socket
     */
    private static function read($socket): string
    {
        $chunk = fread($socket, 65_536);

        if ($chunk === false || ($chunk === '' && (feof($socket) || stream_get_meta_data($socket)['timed_out']))) {
            throw new RuntimeException('The connection ended or timed out before the expected bytes arrived.');
        }

        return $chunk;
    }

    /**
     * @param resource $socket
     */
    private static function readToClose($socket, float $timeout = 30.0): string
    {
        stream_set_timeout($socket, (int) ceil($timeout));
        $wire = (string) stream_get_contents($socket);
        fclose($socket);

        return $wire;
    }
}
