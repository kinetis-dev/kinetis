<?php

declare(strict_types=1);

namespace Kinetis\AmphpAdapter\Tests\Integration;

use Kinetis\AmphpAdapter\Tests\Integration\Support\TestProject;
use Kinetis\AmphpAdapter\Tests\Support\ServerProcess;
use Kinetis\AmphpAdapter\Tests\Support\Wire;
use Kinetis\Runtime\RuntimeAdapterInterface;
use OpenTelemetry\API\Trace\SpanKind;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * A real application on the runtime: `AmphpServer` boots it through
 * `HttpStartup` in forked server processes, with package discovery,
 * kinetis/auth and kinetis/i18n route middleware, the Kernel's global
 * pipeline and OpenTelemetry spans, and requests arrive over real
 * sockets.
 */
final class RuntimeTest extends TestCase
{
    private static ?TestProject $project = null;

    private static ?ServerProcess $server = null;

    private static string $spanFile = '';

    public static function setUpBeforeClass(): void
    {
        self::$project = TestProject::create();
        self::$spanFile = self::$project->root . '/spans.jsonl';
        self::$server = self::start(['KINETIS_TEST_SPAN_FILE' => self::$spanFile]);
    }

    public static function tearDownAfterClass(): void
    {
        self::$server?->stop();
        self::$server = null;
        self::$project?->remove();
        self::$project = null;
    }

    /**
     * Four requests overlap on one process, each suspending in its
     * controller for a different time, so they finish in a different
     * order than they started. Each sees its own user and locale before
     * and after the suspension, whatever ran in between.
     */
    public function test_overlapping_requests_each_keep_their_own_identity_and_locale(): void
    {
        $hostPort = self::server()->hostPort;
        $cases = [
            ['alice-token', 'fr', '0.4', 'alice', 'fr'],
            ['bob-token', 'de', '0.1', 'bob', 'de'],
            ['carol-token', '', '0.2', 'carol', 'en'],
            ['alice-token', 'de', '0', 'alice', 'de'],
        ];

        $raws = array_map(static fn (array $case): string => Wire::raw($hostPort, 'GET', "/whoami?wait={$case[2]}", [
            ['Authorization', "Bearer {$case[0]}"],
            ...($case[1] === '' ? [] : [['Accept-Language', $case[1]]]),
        ]), $cases);

        $results = Wire::concurrently($hostPort, $raws);

        $pids = [];

        foreach ($cases as $index => [, , , $user, $locale]) {
            $response = $results[$index]['response'];
            self::assertSame(200, $response->status, $response->body);
            /** @var array{before: array{user: string, locale: string, scope: int}, after: array{user: string, locale: string, scope: int}, pid: int} $body */
            $body = json_decode($response->body, true, flags: JSON_THROW_ON_ERROR);

            self::assertSame(['user' => $user, 'locale' => $locale], array_intersect_key($body['before'], ['user' => 1, 'locale' => 1]), "request {$index} before suspending");
            self::assertSame(['user' => $user, 'locale' => $locale], array_intersect_key($body['after'], ['user' => 1, 'locale' => 1]), "request {$index} after suspending");
            self::assertSame($body['before']['scope'], $body['after']['scope']);
            $pids[] = $body['pid'];
        }

        self::assertCount(1, array_unique($pids), 'one process served every request');
        self::assertSame([3, 1, 2, 0], array_column($results, 'order'), 'the requests interleaved: the shortest wait finished first');
        self::assertLessThan(0.65, max(array_column($results, 'seconds')), 'the waits overlapped rather than running one after another');
    }

    /**
     * Revolt runs a callback on the Fiber the previous callback ran on
     * whenever that one did not suspend, so requests on one keep-alive
     * connection run on a Fiber an earlier request used. A request served
     * on such a Fiber starts a trace of its own rather than a child of
     * the previous one.
     */
    public function test_a_request_on_a_reused_fiber_has_no_parent_span(): void
    {
        file_put_contents(self::$spanFile, '');
        $hostPort = self::server()->hostPort;
        $reusedAt = null;
        $bodies = self::keepAlive($hostPort, 20);

        foreach ($bodies as $index => $body) {
            /** @var array{fiberRequests: int} $decoded */
            $decoded = json_decode($body, true, flags: JSON_THROW_ON_ERROR);

            if ($reusedAt === null && $decoded['fiberRequests'] > 1) {
                $reusedAt = $index;
            }
        }

        self::assertNotNull($reusedAt, 'a later request ran on a Fiber an earlier request had used');

        $servers = array_values(array_filter(
            self::spans(),
            static fn (array $span): bool => $span['kind'] === SpanKind::KIND_SERVER,
        ));

        self::assertCount(count($bodies), $servers);

        foreach ($servers as $index => $server) {
            self::assertNull($server['parent'], "request {$index} has no parent span");
        }

        self::assertCount(count($servers), array_unique(array_column($servers, 'trace')), 'every request is a trace of its own');

        foreach (self::spans() as $span) {
            if ($span['parent'] !== null) {
                self::assertContains($span['trace'], array_column($servers, 'trace'), 'every child span belongs to one of the requests');
            }
        }
    }

    public function test_a_throwing_controller_is_a_500_and_the_same_process_serves_the_next_request(): void
    {
        $hostPort = self::server()->hostPort;
        $before = self::pidOf($hostPort);

        $failed = Wire::request($hostPort, 'GET', '/throw');

        self::assertSame(500, $failed->status);
        self::assertStringNotContainsString('SENSITIVE_INTERNAL_DETAIL', $failed->body);
        self::assertSame($before, self::pidOf($hostPort));
    }

    /**
     * amphp writes a response's headers and body separately. With
     * Nagle's algorithm on the accepted connection, the second write
     * waits for the client's delayed ACK, about 40 ms per request.
     */
    public function test_keep_alive_requests_do_not_wait_for_a_delayed_ack(): void
    {
        $hostPort = self::server()->hostPort;
        self::keepAlive($hostPort, 1);

        $startedAt = microtime(true);
        $bodies = self::keepAlive($hostPort, 20);
        $elapsed = microtime(true) - $startedAt;

        self::assertCount(20, $bodies);
        self::assertLessThan(0.4, $elapsed, sprintf('20 keep-alive requests took %.0f ms', $elapsed * 1000));
    }

    /**
     * amphp logs every accepted connection and request at debug level;
     * none of it reaches the error log.
     */
    public function test_serving_requests_writes_no_debug_lines_to_the_error_log(): void
    {
        $hostPort = self::server()->hostPort;
        Wire::request($hostPort, 'GET', '/hello');
        Wire::request($hostPort, 'GET', '/pid');

        self::assertStringNotContainsString('[debug]', self::server()->output());
    }

    public function test_a_head_request_gets_the_headers_and_no_body(): void
    {
        $get = Wire::request(self::server()->hostPort, 'GET', '/hello');
        $head = Wire::request(self::server()->hostPort, 'HEAD', '/hello');

        self::assertSame(200, $head->status);
        self::assertSame(['yes'], $head->header('X-Hello'));
        self::assertSame(['11'], $head->header('Content-Length'));
        self::assertSame('', $head->body);
        self::assertSame('hello world', $get->body);
    }

    public function test_a_head_response_with_an_empty_body_keeps_its_declared_content_length(): void
    {
        $head = Wire::request(self::server()->hostPort, 'HEAD', '/sized');

        self::assertSame(200, $head->status);
        self::assertSame(['11'], $head->header('Content-Length'));
        self::assertSame('', $head->body);
    }

    public function test_a_streamed_response_and_an_event_stream_are_refused_with_501(): void
    {
        $expected = json_encode(['error' => RuntimeAdapterInterface::STREAMING_NOT_SUPPORTED_MESSAGE], JSON_THROW_ON_ERROR);

        foreach (['/stream', '/events'] as $path) {
            $response = Wire::request(self::server()->hostPort, 'GET', $path);

            self::assertSame(501, $response->status, $path);
            self::assertSame($expected, $response->body, $path);
        }

        self::assertStringNotContainsString('chunk', self::server()->output(), 'the emitter never ran');
    }

    /**
     * MAX_BODY_SIZE is 1024 here, so the driver's own limit is 2048.
     * RequestBodyMiddleware refuses first in every case: by the declared
     * length before reading, and by the count while reading a chunked
     * body. The connection closes after the refusal, so the unread bytes
     * are never parsed as a request.
     */
    public function test_an_oversized_body_gets_the_kinetis_413_and_the_connection_closes(): void
    {
        $hostPort = self::server()->hostPort;

        $fits = Wire::request($hostPort, 'POST', '/echo', [['Content-Type', 'text/plain']], str_repeat('a', 1000));
        $declared = Wire::request($hostPort, 'POST', '/echo', [['Content-Type', 'text/plain']], str_repeat('a', 5000));
        [$chunkedWire] = Wire::exchange(
            $hostPort,
            "POST /echo HTTP/1.1\r\nHost: {$hostPort}\r\nContent-Type: text/plain\r\nTransfer-Encoding: chunked\r\n\r\n"
            . dechex(5000) . "\r\n" . str_repeat('b', 5000) . "\r\n0\r\n\r\n",
        );
        $chunked = Wire::parse($chunkedWire);

        self::assertSame(200, $fits->status);
        self::assertSame('{"bytes":1000}', $fits->body);

        foreach ([$declared, $chunked] as $refused) {
            self::assertSame(413, $refused->status);
            self::assertStringContainsString('1024', $refused->body, 'the Kinetis refusal names the configured ceiling');
            self::assertSame(['close'], $refused->header('Connection'));
        }
    }

    /**
     * SIGTERM to the supervisor: a request that finishes within
     * APP_SHUTDOWN_TIMEOUT completes, one still running after it is cut,
     * and every process exits.
     */
    public function test_sigterm_drains_in_flight_requests_within_the_shutdown_timeout(): void
    {
        $server = self::start(['APP_SHUTDOWN_TIMEOUT' => '2']);

        try {
            $quick = self::send($server->hostPort, '/slow?seconds=1');
            $long = self::send($server->hostPort, '/slow?seconds=6');
            usleep(300_000);

            $signalled = microtime(true);
            $server->signal(\SIGTERM);

            $quickResponse = Wire::parse(self::readAll($quick));
            $quickDone = microtime(true) - $signalled;
            $longWire = self::readAll($long);
            $exit = $server->waitForExit(10.0);
            $exited = microtime(true) - $signalled;
        } finally {
            $server->stop();
        }

        self::assertSame(200, $quickResponse->status, 'the request that fits the timeout completes');
        self::assertLessThan(2.0, $quickDone);
        self::assertSame('', $longWire, 'the request still running after the timeout is cut without a response');
        self::assertSame(0, $exit);
        self::assertGreaterThan(1.9, $exited, 'the process waited for the shutdown timeout');
        self::assertLessThan(5.0, $exited, 'and exited soon after it');
        self::assertStringContainsString('did not finish within APP_SHUTDOWN_TIMEOUT', $server->output());
    }

    /**
     * SIGTERM closes the listening socket before the processes drain, so
     * a new connection is refused at once rather than completed into a
     * backlog that nothing accepts from and reset when the server exits.
     */
    public function test_after_sigterm_a_new_connection_is_refused_while_a_request_drains(): void
    {
        $server = self::start(['APP_SHUTDOWN_TIMEOUT' => '5']);

        try {
            $slow = self::send($server->hostPort, '/slow?seconds=2');
            usleep(300_000);
            $server->signal(\SIGTERM);
            usleep(500_000);

            $late = @stream_socket_client("tcp://{$server->hostPort}", $errno, $errstr, 2.0);
            $lateAccepted = $late !== false;

            if ($late !== false) {
                fclose($late);
            }

            $slowResponse = Wire::parse(self::readAll($slow));
            $exit = $server->waitForExit(10.0);
        } finally {
            $server->stop();
        }

        self::assertFalse($lateAccepted, 'a connection made after SIGTERM is refused');
        self::assertStringContainsStringIgnoringCase('refused', $errstr);
        self::assertSame(200, $slowResponse->status, 'the request in flight still completes');
        self::assertSame(0, $exit);
    }

    public function test_a_killed_server_process_is_restarted_and_the_server_keeps_answering(): void
    {
        $server = self::start(['APP_CORES' => '2']);

        try {
            $victim = self::pidOf($server->hostPort);
            posix_kill($victim, \SIGKILL);

            $deadline = microtime(true) + 15.0;
            $seen = [];

            while (microtime(true) < $deadline && count(array_diff($seen, [$victim])) < 2) {
                try {
                    $seen[] = self::pidOf($server->hostPort);
                } catch (RuntimeException) {
                    // A connection the killed process had accepted.
                }

                $seen = array_values(array_unique($seen));
            }

            $output = $server->output();
        } finally {
            $server->stop();
        }

        self::assertNotContains($victim, $seen, 'the killed process answers nothing');
        self::assertGreaterThanOrEqual(2, count($seen), 'two processes answer again: the survivor and the replacement');
        self::assertMatchesRegularExpression("/Server process {$victim} \\(slot \\d\\) exited with signal 9/", $output);
    }

    /**
     * $count requests in a row on one keep-alive connection.
     *
     * @return list<string> the response bodies
     */
    private static function keepAlive(string $hostPort, int $count): array
    {
        $socket = stream_socket_client("tcp://{$hostPort}", $errno, $errstr, 5.0);

        if ($socket === false) {
            throw new RuntimeException("Could not connect: {$errstr}");
        }

        stream_set_timeout($socket, 10);
        $bodies = [];

        for ($i = 0; $i < $count; $i++) {
            Wire::writeAll($socket, "GET /pid HTTP/1.1\r\nHost: {$hostPort}\r\n\r\n");
            $length = null;

            while (($line = fgets($socket)) !== false && $line !== "\r\n") {
                if (preg_match('/^content-length:\s*(\d+)/i', $line, $matches) === 1) {
                    $length = (int) $matches[1];
                }
            }

            $bodies[] = $length === null ? '' : (string) fread($socket, $length);
        }

        fclose($socket);

        return $bodies;
    }

    /**
     * @param array<string, string> $env
     */
    private static function start(array $env = []): ServerProcess
    {
        return ServerProcess::start((self::$project ?? throw new RuntimeException('The project is not set up.'))->binary(), [
            'APP_ENV' => 'production',
            'APP_LOCALE' => 'en',
            'APP_LOCALES' => 'en,fr,de',
            'MAX_BODY_SIZE' => '1024',
            'APP_CORES' => '1',
            ...$env,
        ]);
    }

    private static function server(): ServerProcess
    {
        return self::$server ?? throw new RuntimeException('The server is not running.');
    }

    private static function pidOf(string $hostPort): int
    {
        /** @var array{pid: int} $body */
        $body = json_decode(Wire::request($hostPort, 'GET', '/pid')->body, true, flags: JSON_THROW_ON_ERROR);

        return $body['pid'];
    }

    /**
     * @return resource
     */
    private static function send(string $hostPort, string $target)
    {
        $socket = stream_socket_client("tcp://{$hostPort}", $errno, $errstr, 5.0);

        if ($socket === false) {
            throw new RuntimeException("Could not connect: {$errstr}");
        }

        Wire::writeAll($socket, Wire::raw($hostPort, 'GET', $target));

        return $socket;
    }

    /**
     * @param resource $socket
     */
    private static function readAll($socket): string
    {
        stream_set_timeout($socket, 15);
        $wire = (string) stream_get_contents($socket);
        fclose($socket);

        return $wire;
    }

    /**
     * @return list<array{name: string, kind: int, trace: string, span: string, parent: ?string, attributes: array<string, mixed>}>
     */
    private static function spans(): array
    {
        $spans = [];

        foreach (file(self::$spanFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            /** @var array{name: string, kind: int, trace: string, span: string, parent: ?string, attributes: array<string, mixed>} $span */
            $span = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            $spans[] = $span;
        }

        return $spans;
    }
}
