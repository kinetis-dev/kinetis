<?php

declare(strict_types=1);

namespace Kinetis\AmphpAdapter\Tests;

use Amp\ByteStream\ReadableBuffer;
use Amp\ByteStream\ReadableIterableStream;
use Amp\ByteStream\WritableStream;
use Amp\Http\Server\DefaultErrorHandler;
use Amp\Http\Server\Driver\DefaultHttpDriverFactory;
use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler\ClosureRequestHandler;
use Amp\Http\Server\Response;
use Amp\Pipeline\Queue;
use Kinetis\AmphpAdapter\CoalescingHttpDriverFactory;
use Kinetis\AmphpAdapter\CoalescingWritableStream;
use Kinetis\AmphpAdapter\Tests\Fixtures\FakeClient;
use Kinetis\AmphpAdapter\Tests\Fixtures\ReadyChunks;
use Kinetis\AmphpAdapter\Tests\Fixtures\RecordingWritableStream;
use Kinetis\AmphpAdapter\Tests\Support\ServerProcess;
use Kinetis\AmphpAdapter\Tests\Support\Wire;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Revolt\EventLoop;
use RuntimeException;

use function Amp\async;
use function Amp\delay;

/**
 * amphp's own HTTP/1.1 driver, created through the adapter's factory,
 * serving one connection whose writable side records each write it
 * receives: one entry per `send()` the socket would make.
 */
final class CoalescingHttpDriverTest extends TestCase
{
    private const string GET = "GET / HTTP/1.1\r\nHost: example.com\r\n\r\n";

    public function test_a_buffered_response_leaves_in_one_write(): void
    {
        $socket = new RecordingWritableStream();

        self::serve(static fn (): Response => new Response(200, [], 'Hello, World!'), self::GET, $socket);

        self::assertCount(1, $socket->writes);
        self::assertStringStartsWith("HTTP/1.1 200 OK\r\n", $socket->bytes());
        self::assertStringEndsWith("\r\n\r\nHello, World!", $socket->bytes());
    }

    public function test_pipelined_requests_get_every_response_in_order(): void
    {
        $socket = new RecordingWritableStream();

        self::serve(
            static fn (Request $request): Response => new Response(200, [], $request->getUri()->getPath()),
            "GET /one HTTP/1.1\r\nHost: a\r\n\r\nGET /two HTTP/1.1\r\nHost: a\r\n\r\nGET /three HTTP/1.1\r\nHost: a\r\nConnection: close\r\n\r\n",
            $socket,
        );

        self::assertMatchesRegularExpression('/\/one.*\/two.*\/three$/s', $socket->bytes());
        self::assertCount(3, $socket->writes, 'one write per response');
        self::assertTrue($socket->ended);
    }

    public function test_a_streamed_body_gets_its_headers_before_its_first_chunk_is_ready(): void
    {
        $socket = new RecordingWritableStream();
        $startedAt = microtime(true);

        self::serve(static function (): Response {
            $queue = new Queue();
            EventLoop::delay(0.2, static function () use ($queue): void {
                $queue->pushAsync('late chunk')->ignore();
                $queue->complete();
            });

            return new Response(200, [], new ReadableIterableStream($queue->pipe()));
        }, self::GET, $socket);

        self::assertCount(2, $socket->writes, 'the headers, then the chunk with the terminator');
        [[$headersAt, $headers], [$chunkAt, $chunk]] = $socket->writes;

        self::assertLessThan(0.1, $headersAt - $startedAt, 'the headers do not wait for the first chunk');
        self::assertStringEndsWith("transfer-encoding: chunked\r\n\r\n", $headers);
        self::assertGreaterThanOrEqual(0.19, $chunkAt - $startedAt);
        self::assertSame("a\r\nlate chunk\r\n0\r\n\r\n", $chunk);
    }

    public function test_a_body_beyond_the_threshold_arrives_intact_in_bounded_writes_and_holds_its_producer_back(): void
    {
        $chunks = [];

        for ($i = 0; $i < 256; $i++) {
            $chunks[] = str_repeat(chr(65 + $i % 26), 8192);
        }

        $produced = 0;
        $furthestAhead = 0;
        $socket = new RecordingWritableStream(latency: 0.001);
        $body = new ReadyChunks($chunks, static function (string $chunk) use (&$produced, &$furthestAhead, $socket): void {
            $produced += strlen($chunk);
            $furthestAhead = max($furthestAhead, $produced - strlen($socket->bytes()));
        });

        self::serve(static fn (): Response => new Response(200, [], $body), self::GET, $socket);

        $wire = $socket->bytes();
        $separator = strpos($wire, "\r\n\r\n");
        self::assertNotFalse($separator);
        self::assertSame(implode('', $chunks), self::dechunk(substr($wire, $separator + 4)));

        $bound = CoalescingWritableStream::FLUSH_THRESHOLD + 8192 + 16;
        self::assertLessThanOrEqual(36, count($socket->writes), '2 MiB in threshold-sized writes, not one per chunk');
        self::assertLessThanOrEqual($bound, max(array_map(strlen(...), array_column($socket->writes, 1))));
        self::assertLessThanOrEqual($bound, $furthestAhead, 'the producer waits for the connection');
    }

    /**
     * The driver closes the connection right after its last response
     * once the client has stopped sending. A response the connection has
     * not taken yet is still delivered before the close.
     */
    public function test_a_close_right_after_a_response_waits_for_the_response_to_be_written(): void
    {
        $socket = new RecordingWritableStream(latency: 0.05);

        $client = self::serve(static fn (): Response => new Response(200, [], 'Hello, World!'), self::GET, $socket);

        self::assertStringEndsWith("\r\n\r\nHello, World!", $socket->bytes());
        self::assertTrue($client->isClosed());
        self::assertTrue($socket->isClosed());
    }

    /**
     * The server stops only the drivers still handling a connection, so
     * a driver whose client has left keeps handling it until the last
     * response is written.
     */
    public function test_a_connection_is_handled_until_its_last_response_is_written(): void
    {
        $socket = new RecordingWritableStream(latency: 0.2);
        $client = new FakeClient(connection: $socket);
        $driver = (new CoalescingHttpDriverFactory(new DefaultHttpDriverFactory(new NullLogger())))->createHttpDriver(
            new ClosureRequestHandler(static fn (): Response => new Response(200, [], 'Hello, World!')),
            new DefaultErrorHandler(),
            $client,
        );

        $driver->handleClient($client, new ReadableBuffer(self::GET), $socket);

        self::assertStringEndsWith("\r\n\r\nHello, World!", $socket->bytes());
    }

    /**
     * A graceful stop returns once the connection has taken the response
     * it was serving: the driver's own stop waits only until the response
     * is buffered, and the process exits after the stop.
     */
    public function test_a_stop_returns_only_once_the_buffered_response_is_written(): void
    {
        $socket = new RecordingWritableStream(latency: 0.2);
        $client = new FakeClient(connection: $socket);
        $driver = (new CoalescingHttpDriverFactory(new DefaultHttpDriverFactory(new NullLogger())))->createHttpDriver(
            new ClosureRequestHandler(static fn (): Response => new Response(200, [], 'Hello, World!')),
            new DefaultErrorHandler(),
            $client,
        );

        // One request, then the connection stays open and idle.
        $requests = new Queue();
        $requests->pushAsync(self::GET)->ignore();
        $serving = async(static fn () => $driver->handleClient($client, new ReadableIterableStream($requests->pipe()), $socket));
        delay(0.05);

        self::assertSame([], $socket->writes, 'the response is still waiting for the connection');

        $driver->stop();

        self::assertStringContainsString("\r\n\r\nHello, World!", $socket->bytes());

        $requests->complete();
        $serving->await();
    }

    /**
     * Nagle's algorithm holds a second write until the client ACKs the
     * first, which a client delays by about 40 ms. This server process
     * runs the adapter on a listener without `TCP_NODELAY`, so its
     * keep-alive requests are fast only while each response leaves in
     * one write.
     */
    public function test_a_keep_alive_response_leaves_in_one_segment_on_a_real_socket(): void
    {
        $server = ServerProcess::start(__DIR__ . '/Fixtures/nagle-server.php');

        try {
            $socket = stream_socket_client("tcp://{$server->hostPort}", $errno, $errstr, 5.0)
                ?: throw new RuntimeException("Could not connect: {$errstr}");
            stream_set_timeout($socket, 10);
            $elapsed = 0.0;

            for ($i = 0; $i < 21; $i++) {
                $startedAt = microtime(true);
                Wire::writeAll($socket, "GET / HTTP/1.1\r\nHost: {$server->hostPort}\r\n\r\n");

                while (($line = fgets($socket)) !== false && $line !== "\r\n");

                self::assertSame('hello', fread($socket, 5));
                $elapsed += $i === 0 ? 0.0 : microtime(true) - $startedAt;
            }

            fclose($socket);
        } finally {
            $server->stop();
        }

        self::assertLessThan(0.4, $elapsed, sprintf('20 keep-alive requests took %.0f ms', $elapsed * 1000));
    }

    /**
     * Serves $request on one connection that ends after it, the way a
     * client that half-closes does, and returns once the driver has
     * finished with the connection.
     *
     * @param \Closure(Request): Response $handler
     */
    private static function serve(\Closure $handler, string $request, WritableStream $socket): FakeClient
    {
        $client = new FakeClient(connection: $socket);
        $driver = (new CoalescingHttpDriverFactory(new DefaultHttpDriverFactory(new NullLogger())))
            ->createHttpDriver(new ClosureRequestHandler($handler), new DefaultErrorHandler(), $client);

        $driver->handleClient($client, new ReadableBuffer($request), $socket);

        $deadline = microtime(true) + 5;

        while (!$client->isClosed() && microtime(true) < $deadline) {
            delay(0.01);
        }

        return $client;
    }

    private static function dechunk(string $body): string
    {
        $decoded = '';

        while (preg_match('/^([0-9a-f]+)\r\n/', $body, $matches) === 1) {
            $size = (int) hexdec($matches[1]);
            $decoded .= substr($body, strlen($matches[0]), $size);
            $body = substr($body, strlen($matches[0]) + $size + 2);

            if ($size === 0) {
                break;
            }
        }

        return $decoded;
    }
}
