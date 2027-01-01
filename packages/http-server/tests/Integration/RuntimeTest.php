<?php

declare(strict_types=1);

namespace Kinetis\HttpServer\Tests\Integration;

use Kinetis\HttpServer\Tests\Integration\Support\TestProject;
use Kinetis\HttpServer\Tests\Support\ServerProcess;
use Kinetis\HttpServer\Tests\Support\Wire;
use Kinetis\Testing\Runtime\WireResponse;
use OpenTelemetry\API\Trace\SpanKind;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * A real application on the runtime: `HttpServer` boots it through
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
     * Requests on one keep-alive connection follow each other on the
     * Fibers the adapter parks between requests, and each still starts a
     * trace of its own rather than a child of the previous one.
     */
    public function test_requests_on_reused_fibers_each_start_a_trace_of_their_own(): void
    {
        file_put_contents(self::$spanFile, '');
        $hostPort = self::server()->hostPort;
        $bodies = self::keepAlive($hostPort, 20);
        $served = [];

        foreach ($bodies as $body) {
            /** @var array{fiberRequests: int} $decoded */
            $decoded = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
            $served[] = $decoded['fiberRequests'];
        }

        self::assertGreaterThan(1, max($served), 'no request ran on a Fiber an earlier request had used');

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
     * With Nagle's algorithm on the accepted connection, a response
     * written in two parts waits for the client's delayed ACK, about
     * 40 ms per request.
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
     * Nothing a response on a kept-alive connection carries depends on
     * how many requests the connection served before it.
     */
    public function test_the_twentieth_response_on_a_keep_alive_connection_has_the_headers_of_the_first(): void
    {
        $hostPort = self::server()->hostPort;
        $responses = Wire::keepAlive($hostPort, array_fill(0, 20, "GET /hello HTTP/1.1\r\nHost: {$hostPort}\r\n\r\n"));
        $headers = static fn (WireResponse $response): array => array_values(array_filter(
            $response->headers,
            static fn (array $header): bool => strcasecmp($header[0], 'Date') !== 0,
        ));

        self::assertSame('hello world', $responses[19]->body);
        self::assertSame(['nosniff'], $responses[0]->header('X-Content-Type-Options'));
        self::assertSame($headers($responses[0]), $headers($responses[19]));
    }

    /**
     * SecurityHeadersMiddleware wraps the exception handler, so a Kernel
     * 404, a controller failure and a streamed response carry the same
     * default set as a plain answer, with a telemetry backend installed
     * and without one. The server's own refusals never reach the Kernel
     * and carry none.
     */
    public function test_errors_and_streams_carry_the_default_security_headers(): void
    {
        $expected = [
            'X-Content-Type-Options' => ['nosniff'],
            'X-Frame-Options' => ['DENY'],
            'Referrer-Policy' => ['strict-origin-when-cross-origin'],
        ];
        $untraced = self::start();

        try {
            foreach (['with telemetry' => self::server()->hostPort, 'without telemetry' => $untraced->hostPort] as $case => $hostPort) {
                foreach (['/hello' => 200, '/missing' => 404, '/throw' => 500, '/stream' => 200] as $path => $status) {
                    $response = Wire::request($hostPort, 'GET', $path);
                    self::assertSame($status, $response->status, "{$path} {$case}");

                    foreach ($expected as $name => $value) {
                        self::assertSame($value, $response->header($name), "{$name} on {$path} {$case}");
                    }
                }
            }
        } finally {
            $untraced->stop();
        }
    }

    /**
     * A chunked body, a sized one and none follow each other on one
     * connection, each read whole and none taken for the next request.
     */
    public function test_chunked_and_sized_bodies_on_one_keep_alive_connection_stay_in_their_requests(): void
    {
        $hostPort = self::server()->hostPort;
        $responses = Wire::keepAlive($hostPort, [
            "POST /echo HTTP/1.1\r\nHost: {$hostPort}\r\nContent-Type: text/plain\r\nTransfer-Encoding: chunked\r\n\r\n"
            . "5\r\nabcde\r\n3\r\nfgh\r\n0\r\n\r\n",
            "POST /echo HTTP/1.1\r\nHost: {$hostPort}\r\nContent-Type: text/plain\r\nContent-Length: 4\r\n\r\nwxyz",
            "GET /hello HTTP/1.1\r\nHost: {$hostPort}\r\n\r\n",
        ]);

        self::assertSame(['{"bytes":8}', '{"bytes":4}', 'hello world'], array_map(static fn (WireResponse $r): string => $r->body, $responses));
        self::assertSame([['keep-alive'], ['keep-alive'], ['keep-alive']], array_map(static fn (WireResponse $r): array => $r->header('Connection'), $responses));
    }

    public function test_an_empty_chunked_body_is_empty_and_keeps_the_connection(): void
    {
        $hostPort = self::server()->hostPort;
        $responses = Wire::keepAlive($hostPort, [
            "POST /echo HTTP/1.1\r\nHost: {$hostPort}\r\nContent-Type: text/plain\r\nTransfer-Encoding: chunked\r\n\r\n0\r\n\r\n",
            "GET /hello HTTP/1.1\r\nHost: {$hostPort}\r\n\r\n",
        ]);

        self::assertSame(['{"bytes":0}', 'hello world'], array_map(static fn (WireResponse $r): string => $r->body, $responses));
    }

    /**
     * A handler that never reads its request's body does not leave those
     * bytes to be parsed as the next request on the connection.
     */
    public function test_a_body_the_handler_ignores_does_not_reach_the_next_request(): void
    {
        $hostPort = self::server()->hostPort;
        $responses = Wire::keepAlive($hostPort, [
            "POST /ignore HTTP/1.1\r\nHost: {$hostPort}\r\nContent-Type: text/plain\r\nContent-Length: 30\r\n\r\n"
            . "GET /pid HTTP/1.1\r\nHost: x\r\n\r\n",
            "GET /hello HTTP/1.1\r\nHost: {$hostPort}\r\n\r\n",
        ]);

        self::assertSame(['ignored', 'hello world'], array_map(static fn (WireResponse $r): string => $r->body, $responses));
    }

    /**
     * Serving requests logs nothing at debug level to the error log.
     */
    public function test_serving_requests_writes_no_debug_lines_to_the_error_log(): void
    {
        $hostPort = self::server()->hostPort;
        Wire::request($hostPort, 'GET', '/hello');
        Wire::request($hostPort, 'GET', '/pid');

        self::assertStringNotContainsString('[debug]', self::server()->output());
    }

    public function test_a_query_request_binds_its_body(): void
    {
        $response = Wire::request(self::server()->hostPort, 'QUERY', '/search', [['Content-Type', 'application/json']], '{"term":"kinetis","limit":5}');

        self::assertSame(200, $response->status);
        self::assertSame(['term' => 'kinetis', 'limit' => 5], json_decode($response->body, true));
    }

    /** No HEAD route declares /hello, so its GET route answers HEAD. */
    public function test_a_head_request_on_a_get_route_gets_the_headers_and_no_body(): void
    {
        $get = Wire::request(self::server()->hostPort, 'GET', '/hello');
        $head = Wire::request(self::server()->hostPort, 'HEAD', '/hello');

        self::assertSame(200, $head->status);
        self::assertSame(['yes'], $head->header('X-Hello'));
        self::assertSame(['11'], $head->header('Content-Length'));
        self::assertSame('', $head->body);
        self::assertSame('hello world', $get->body);
    }

    public function test_an_explicit_head_route_wins_and_keeps_its_declared_content_length(): void
    {
        $head = Wire::request(self::server()->hostPort, 'HEAD', '/sized');

        self::assertSame(200, $head->status);
        self::assertSame(['head'], $head->header('X-Route'));
        self::assertSame(['11'], $head->header('Content-Length'));
        self::assertSame('', $head->body);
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
     * A client that leaves while its request runs does not end the drain:
     * the request still runs to its end before the process exits, rather
     * than the application and its pools being disposed under it.
     */
    public function test_a_client_that_leaves_during_the_drain_does_not_cut_its_request_short(): void
    {
        $server = self::start(['APP_SHUTDOWN_TIMEOUT' => '5']);
        $record = (string) tempnam(sys_get_temp_dir(), 'kinetis-drain-');
        unlink($record);

        try {
            $slow = self::send($server->hostPort, '/slow/record?seconds=1&record=' . rawurlencode($record));
            usleep(300_000);
            $server->signal(\SIGTERM);
            usleep(200_000);
            fclose($slow);

            $exit = $server->waitForExit(10.0);
            $done = is_file($record) ? (string) file_get_contents($record) : '';
        } finally {
            $server->stop();
            @unlink($record);
        }

        self::assertSame(0, $exit);
        self::assertSame('done', $done, 'the process exited before the request whose client left had finished');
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

    /**
     * Ctrl-C, `kill -- -PGID` or a control-group stop signals every
     * process at once: each server process starts draining on its own
     * signal, and the supervisor's forwarded SIGTERM then reaches it as a
     * second one, which must not end the drain.
     */
    public function test_a_signal_to_the_whole_process_group_lets_in_flight_requests_finish(): void
    {
        $server = self::start(['APP_SHUTDOWN_TIMEOUT' => '5', 'APP_CORES' => '2'], ownProcessGroup: true);

        try {
            $slow = self::send($server->hostPort, '/slow?seconds=1');
            usleep(300_000);
            $server->signalGroup(\SIGINT);

            $wire = self::readAll($slow);
            $exit = $server->waitForExit(15.0);
            $output = $server->output();
        } finally {
            $server->stop();
        }

        self::assertNotSame('', $wire, "the draining process was killed before it answered:\n{$output}");
        self::assertSame(200, Wire::parse($wire)->status);
        self::assertStringContainsString('"slept":1', Wire::parse($wire)->body);
        self::assertSame(0, $exit);
    }

    /**
     * A supervisor killed outright leaves its server processes without
     * anyone to stop them: each sees its channel close, drains like on
     * SIGTERM, so its in-flight request still completes, and exits
     * within APP_SHUTDOWN_TIMEOUT.
     */
    public function test_server_processes_drain_and_exit_once_the_supervisor_is_killed(): void
    {
        $server = self::start(['APP_SHUTDOWN_TIMEOUT' => '3']);
        $worker = 0;

        try {
            $worker = self::pidOf($server->hostPort);
            $slow = self::send($server->hostPort, '/slow?seconds=1');
            usleep(300_000);
            $killed = microtime(true);
            $server->signal(\SIGKILL);

            $response = Wire::parse(self::readAll($slow));
            $exited = self::waitForProcessExit($worker, 3.0 + 3.0);
            $after = microtime(true) - $killed;
        } finally {
            if ($worker > 0 && self::isAlive($worker)) {
                posix_kill($worker, \SIGKILL);
            }

            $server->stop();
        }

        self::assertSame(200, $response->status, 'the request in flight when the supervisor died completes');
        self::assertTrue($exited, "server process {$worker} still runs {$after} s after its supervisor was killed");
    }

    /**
     * A server process signalled on its own, not through the supervisor,
     * drains its in-flight request before it exits, and the supervisor
     * replaces it.
     */
    public function test_a_server_process_signalled_directly_drains_its_in_flight_request(): void
    {
        $server = self::start(['APP_SHUTDOWN_TIMEOUT' => '5']);

        try {
            $worker = self::pidOf($server->hostPort);
            $slow = self::send($server->hostPort, '/slow?seconds=1');
            usleep(300_000);
            posix_kill($worker, \SIGTERM);

            $response = Wire::parse(self::readAll($slow));
            $output = $server->waitForOutput("/Server process {$worker} \\(slot \\d\\) exited with code 0/", 10.0);
            $replacement = self::pidOf($server->hostPort);
        } finally {
            $server->stop();
        }

        self::assertSame(200, $response->status, $output);
        self::assertStringContainsString('"pid":' . $worker, $response->body, 'the signalled process answered');
        self::assertNotSame($worker, $replacement);
    }

    /**
     * One request fails while others on the same process are suspended
     * mid-request; those finish with their own answers.
     */
    public function test_a_failing_request_leaves_the_requests_suspended_beside_it_intact(): void
    {
        $hostPort = self::server()->hostPort;
        $results = Wire::concurrently($hostPort, [
            Wire::raw($hostPort, 'GET', '/slow?seconds=0.3'),
            Wire::raw($hostPort, 'GET', '/slow?seconds=0.4'),
            Wire::raw($hostPort, 'GET', '/throw'),
            Wire::raw($hostPort, 'GET', '/slow?seconds=0.5'),
        ]);

        $statuses = array_map(static fn (array $result): int => $result['response']->status, $results);
        self::assertSame([200, 200, 500, 200], $statuses);

        $pids = [];

        foreach ([0 => '0.3', 1 => '0.4', 3 => '0.5'] as $index => $seconds) {
            /** @var array{slept: float, pid: int} $body */
            $body = json_decode($results[$index]['response']->body, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame((float) $seconds, (float) $body['slept']);
            $pids[] = $body['pid'];
        }

        self::assertSame([1, 2, 0, 3], array_column($results, 'order'), 'the failure finished while the others were suspended');
        self::assertCount(1, array_unique($pids), 'one process served every request');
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
        return array_map(
            static fn (WireResponse $response): string => $response->body,
            Wire::keepAlive($hostPort, array_fill(0, $count, "GET /pid HTTP/1.1\r\nHost: {$hostPort}\r\n\r\n")),
        );
    }

    /**
     * @param array<string, string> $env
     */
    private static function start(array $env = [], bool $ownProcessGroup = false): ServerProcess
    {
        return ServerProcess::start((self::$project ?? throw new RuntimeException('The project is not set up.'))->binary(), [
            'APP_ENV' => 'production',
            'APP_LOCALE' => 'en',
            'APP_LOCALES' => 'en,fr,de',
            'MAX_BODY_SIZE' => '1024',
            'APP_CORES' => '1',
            ...$env,
        ], ownProcessGroup: $ownProcessGroup);
    }

    private static function server(): ServerProcess
    {
        return self::$server ?? throw new RuntimeException('The server is not running.');
    }

    /**
     * Whether $pid ended within $seconds. A process whose parent died is
     * reparented to this container's init, possibly this test process,
     * which does not reap it, so a zombie counts as ended.
     */
    private static function waitForProcessExit(int $pid, float $seconds): bool
    {
        $deadline = microtime(true) + $seconds;

        while (microtime(true) < $deadline) {
            if (!self::isAlive($pid)) {
                return true;
            }

            usleep(50_000);
        }

        return !self::isAlive($pid);
    }

    private static function isAlive(int $pid): bool
    {
        $status = @file_get_contents("/proc/{$pid}/status");

        return $status !== false && preg_match('/^State:\s+Z/m', $status) !== 1;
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
