<?php

declare(strict_types=1);

namespace Kinetis\HttpServer\Tests;

use Closure;
use Fiber;
use InvalidArgumentException;
use Kinetis\Async\Timer;
use Kinetis\Config\Config;
use Kinetis\Http\CallableRequestHandler;
use Kinetis\Http\Middleware\SecurityHeadersMiddleware;
use Kinetis\Http\Responses\BufferedResponse;
use Kinetis\Http\Responses\HtmlResponse;
use Kinetis\Http\Responses\JsonResponse;
use Kinetis\Http\Responses\PlainTextResponse;
use Kinetis\Http\StreamedResponse;
use Kinetis\Http\StringStream;
use Kinetis\Http\TrustedProxies;
use Kinetis\HttpServer\Connection;
use Kinetis\HttpServer\Server;
use Kinetis\Orm\EntityManagerRegistry;
use Kinetis\Orm\Exception\CrossFiberAccessException;
use Kinetis\Orm\Metadata\MetadataRegistry;
use Kinetis\Orm\OrmFactoryRegistry;
use Kinetis\ProcessSupervisor\DispatchChannel;
use Kinetis\Runtime\ClientConnectionInterface;
use Kinetis\Runtime\ResponseWriter;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Revolt\EventLoop;
use RuntimeException;

/**
 * Connections over socket pairs in this process, with this test as the
 * client: what reaches the wire, and what reaches the handler, for each
 * request a client can send.
 */
final class ConnectionTest extends TestCase
{
    private const int CEILING = 1_024;

    /** Seconds the test server keeps a kept-alive connection idle; only a sweep enforces it. */
    private const float IDLE_TIMEOUT = 0.2;

    /** Seconds the test server lets unsent output go without a byte written. */
    private const float WRITE_TIMEOUT = 0.3;

    private ?Server $server = null;

    /** The connection {@see connect()} opened last. */
    private ?Connection $connection = null;

    /** @var resource|null the supervisor's end of the dispatch channel */
    private $supervisor = null;

    /** @var list<resource> */
    private array $clients = [];

    private int $handled = 0;

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->clients as $client) {
            if (\is_resource($client)) {
                fclose($client);
            }
        }

        if (\is_resource($this->supervisor)) {
            fclose($this->supervisor);
        }
    }

    public function test_two_pipelined_requests_in_one_write_are_both_answered(): void
    {
        $client = $this->connect(static fn (ServerRequestInterface $request): ResponseInterface => new Response(200, [], $request->getUri()->getPath()));

        fwrite($client, "GET /one HTTP/1.1\r\nHost: a\r\n\r\nGET /two HTTP/1.1\r\nHost: a\r\n\r\n");
        $wire = self::readUntil($client, static fn (string $wire): bool => substr_count($wire, 'HTTP/1.1 200') === 2 && str_ends_with($wire, '/two'));

        self::assertSame(2, $this->handled);
        self::assertStringContainsString("Content-Length: 4\r\nConnection: keep-alive\r\n\r\n/one", $wire);
        self::assertStringEndsWith("Content-Length: 4\r\nConnection: keep-alive\r\n\r\n/two", $wire);
    }

    /**
     * A client that stops reading its response holds output the socket
     * cannot take; once none of it is written for the write timeout, the
     * connection closes as if the client had left, and the process goes
     * on serving other clients.
     */
    public function test_a_client_that_stops_reading_is_closed_after_the_write_timeout(): void
    {
        $body = str_repeat('a', 8 * 1024 * 1024);
        $handler = static fn (ServerRequestInterface $request): ResponseInterface => new Response(
            200,
            [],
            $request->getUri()->getPath() === '/large' ? $body : 'ok',
        );
        $stalled = $this->connect($handler);
        $connection = $this->connection;

        fwrite($stalled, "GET /large HTTP/1.1\r\nHost: a\r\n\r\n");
        self::wait(self::WRITE_TIMEOUT / 2);
        self::assertFalse($connection?->isGone(), 'the connection closed before the write timeout');

        self::wait(self::WRITE_TIMEOUT + 0.2);
        self::assertTrue($connection?->isGone(), 'a client that stopped reading still holds its connection');

        $other = $this->connect($handler);
        fwrite($other, "GET / HTTP/1.1\r\nHost: a\r\n\r\n");
        self::assertStringEndsWith('ok', self::readUntil($other, static fn (string $wire): bool => str_ends_with($wire, 'ok')));
    }

    /**
     * A client that reads slowly, but never lets the write timeout pass
     * without taking some of its response, receives all of it however
     * long that takes.
     */
    public function test_a_slow_reader_that_keeps_reading_receives_the_whole_response(): void
    {
        $body = str_repeat('b', 2 * 1024 * 1024);
        $client = $this->connect(static fn (): ResponseInterface => new Response(200, [], $body));
        $started = microtime(true);
        $wire = '';

        fwrite($client, "GET / HTTP/1.1\r\nHost: a\r\n\r\n");

        while (!str_ends_with($wire, $body) && microtime(true) - $started < 20.0) {
            self::wait(self::WRITE_TIMEOUT / 3);
            // fread() returns at most one 8 KiB chunk per call, and the
            // server's socket reports writable again only once a large
            // part of its send buffer is free, so each pause takes
            // enough for the server to write more within the timeout.
            for ($read = 0; $read < 16; $read++) {
                $wire .= (string) fread($client, 8_192);
            }
        }

        self::assertStringEndsWith($body, $wire);
        self::assertGreaterThan(self::WRITE_TIMEOUT * 2, microtime(true) - $started, 'the response arrived too fast to test a slow reader');
        self::assertFalse($this->connection?->isGone());
    }

    public function test_a_kept_alive_connection_closes_once_idle_past_the_configured_timeout(): void
    {
        $client = $this->connect(static fn (): ResponseInterface => new Response(200, [], 'ok'));

        fwrite($client, "GET / HTTP/1.1\r\nHost: a\r\n\r\n");
        self::readUntil($client, static fn (string $wire): bool => str_ends_with($wire, 'ok'));

        $this->connection?->expire(microtime(true));
        self::wait(0.01);
        fwrite($client, "GET / HTTP/1.1\r\nHost: a\r\n\r\n");
        self::readUntil($client, static fn (string $wire): bool => str_ends_with($wire, 'ok'));

        self::wait(self::IDLE_TIMEOUT + 0.05);
        $this->connection?->expire(microtime(true));
        self::readUntil($client, static fn (string $wire, bool $closed): bool => $wire === '' && $closed);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function ambiguousFraming(): iterable
    {
        yield 'Content-Length and Transfer-Encoding' => ["POST / HTTP/1.1\r\nHost: a\r\nContent-Length: 5\r\nTransfer-Encoding: chunked\r\n\r\n0\r\n\r\n"];
        yield 'two different Content-Lengths' => ["POST / HTTP/1.1\r\nHost: a\r\nContent-Length: 1\r\nContent-Length: 2\r\n\r\nab"];
        yield 'a bare LF' => ["GET / HTTP/1.1\nHost: a\r\n\r\n"];
        yield 'a non-empty trailer' => ["POST / HTTP/1.1\r\nHost: a\r\nTransfer-Encoding: chunked\r\n\r\n1\r\na\r\n0\r\nX-T: 1\r\n\r\n"];
    }

    #[DataProvider('ambiguousFraming')]
    public function test_ambiguous_framing_is_a_400_that_closes_and_never_reaches_the_handler(string $raw): void
    {
        $client = $this->connect(static fn (): ResponseInterface => new Response(200));

        fwrite($client, $raw);
        $wire = self::readUntil($client, static fn (string $wire, bool $ended): bool => $ended);

        self::assertStringStartsWith("HTTP/1.1 400 Bad Request\r\n", $wire);
        self::assertStringContainsString("Connection: close\r\n", $wire);
        self::assertStringEndsWith('{"error":"Bad Request"}', $wire);
        self::assertSame(0, $this->handled);
    }

    public function test_a_declared_length_one_byte_over_the_ceiling_is_refused_before_the_body_is_read(): void
    {
        $client = $this->connect(static fn (): ResponseInterface => new Response(200));

        // The head alone: no body byte is sent before the answer.
        fwrite($client, "POST /echo HTTP/1.1\r\nHost: a\r\nContent-Length: " . (self::CEILING + 1) . "\r\n\r\n");
        $wire = self::readUntil($client, static fn (string $wire): bool => str_contains($wire, '}'));

        self::assertStringStartsWith("HTTP/1.1 413 Request Entity Too Large\r\n", $wire);
        self::assertStringContainsString("Connection: close\r\n", $wire);
        self::assertStringEndsWith('{"error":"Request body exceeds the maximum allowed size of 1024 bytes."}', $wire);
        self::assertSame(0, $this->handled);
    }

    /**
     * What a refused client goes on sending is read and dropped, never
     * buffered.
     */
    public function test_the_body_of_a_refused_request_is_dropped_as_it_arrives(): void
    {
        $client = $this->connect(static fn (): ResponseInterface => new Response(200));
        $body = 8 * 1024 * 1024;

        fwrite($client, "POST /echo HTTP/1.1\r\nHost: a\r\nContent-Length: {$body}\r\n\r\n");
        self::readUntil($client, static fn (string $wire): bool => str_contains($wire, '}'));

        $chunk = str_repeat('a', 65_536);
        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage();

        for ($sent = 0; $sent < $body;) {
            $written = @fwrite($client, $chunk);
            $sent += $written === false ? 0 : $written;
            self::wait(0.0);
        }

        self::assertLessThan(1024 * 1024, memory_get_peak_usage() - $before, 'the server buffered the body it refused');
        self::assertSame(0, $this->handled);
    }

    /**
     * A chunked body's framing is dropped as each chunk is decoded: a body
     * of one-byte chunks, each carrying a chunk extension near the line
     * limit, holds the buffer to about a read however long its framing.
     */
    public function test_a_chunked_bodys_framing_is_not_kept_while_the_body_is_read(): void
    {
        $client = $this->connect(static fn (ServerRequestInterface $request): ResponseInterface => new Response(200, [], (string) $request->getBody()));
        $chunk = '1;' . str_repeat('e', 1_000) . "\r\nx\r\n";
        $chunks = self::CEILING - 1;
        $buffered = 0;

        fwrite($client, "POST / HTTP/1.1\r\nHost: a\r\nTransfer-Encoding: chunked\r\n\r\n");

        for ($sent = 0; $sent < $chunks;) {
            $written = @fwrite($client, str_repeat($chunk, min(64, $chunks - $sent)));
            $sent += $written === false ? 0 : intdiv($written, \strlen($chunk));
            self::assertSame(0, $written === false ? 0 : $written % \strlen($chunk), 'a partial batch was written');
            self::wait(0.0);
            $buffered = max($buffered, \strlen((string) (new \ReflectionProperty(Connection::class, 'buffer'))->getValue($this->connection)));
        }

        fwrite($client, "0\r\n\r\n");
        $wire = self::readUntil($client, static fn (string $wire): bool => str_ends_with($wire, str_repeat('x', $chunks)));

        self::assertStringStartsWith("HTTP/1.1 200 OK\r\n", $wire);
        self::assertLessThan(2 * Connection::READ_BYTES, $buffered, 'the framing of the decoded chunks stayed buffered');
    }

    /**
     * A chunked body read across two writes, its decoded chunks dropped
     * from the buffer in between, stays in its own request, and the
     * request pipelined behind it is read from the bytes left over.
     */
    public function test_a_chunked_body_split_across_reads_keeps_the_pipelined_request_behind_it_whole(): void
    {
        $client = $this->connect(static fn (ServerRequestInterface $request): ResponseInterface => new Response(
            200,
            [],
            $request->getUri()->getPath() . '=' . $request->getBody(),
        ));

        fwrite($client, "POST /one HTTP/1.1\r\nHost: a\r\nTransfer-Encoding: chunked\r\n\r\n3\r\nabc\r\n2\r\nd");
        self::wait(0.02);
        self::assertSame(0, $this->handled);
        fwrite($client, "e\r\n0\r\n\r\nPOST /two HTTP/1.1\r\nHost: a\r\nContent-Length: 2\r\n\r\nfg");
        $wire = self::readUntil($client, static fn (string $wire): bool => str_ends_with($wire, '/two=fg'));

        self::assertSame(2, $this->handled);
        self::assertStringContainsString("\r\n\r\n/one=abcde", $wire);
    }

    public function test_a_handler_that_throws_is_a_500_and_the_connection_serves_the_next_request(): void
    {
        $client = $this->connect(static function (ServerRequestInterface $request): ResponseInterface {
            if ($request->getUri()->getPath() === '/sync') {
                throw new RuntimeException('SENSITIVE_INTERNAL_DETAIL');
            }

            if ($request->getUri()->getPath() === '/after-await') {
                Timer::delay(0.01);

                throw new RuntimeException('SENSITIVE_INTERNAL_DETAIL');
            }

            return new Response(200, [], 'next');
        });

        fwrite($client, "GET /sync HTTP/1.1\r\nHost: a\r\n\r\n");
        $sync = self::readUntil($client, static fn (string $wire): bool => str_ends_with($wire, '}'));
        fwrite($client, "GET /after-await HTTP/1.1\r\nHost: a\r\n\r\n");
        $afterAwait = self::readUntil($client, static fn (string $wire): bool => str_ends_with($wire, '}'));
        fwrite($client, "GET /next HTTP/1.1\r\nHost: a\r\n\r\n");
        $next = self::readUntil($client, static fn (string $wire): bool => str_ends_with($wire, 'next'));

        foreach ([$sync, $afterAwait] as $failed) {
            self::assertStringStartsWith("HTTP/1.1 500 Internal Server Error\r\n", $failed);
            self::assertStringNotContainsString('SENSITIVE_INTERNAL_DETAIL', $failed);
        }

        self::assertStringStartsWith("HTTP/1.1 200 OK\r\n", $next);
    }

    public function test_a_request_suspended_beside_a_failing_one_completes(): void
    {
        $handler = static function (ServerRequestInterface $request): ResponseInterface {
            if ($request->getUri()->getPath() === '/throw') {
                throw new RuntimeException('failed');
            }

            Timer::delay(0.2);

            return new Response(200, [], 'slept');
        };
        $slow = $this->connect($handler);
        $failing = $this->connect($handler);

        fwrite($slow, "GET /slow HTTP/1.1\r\nHost: a\r\n\r\n");
        fwrite($failing, "GET /throw HTTP/1.1\r\nHost: a\r\n\r\n");

        self::assertStringStartsWith('HTTP/1.1 500', self::readUntil($failing, static fn (string $wire): bool => str_ends_with($wire, '}')));
        self::assertStringEndsWith('slept', self::readUntil($slow, static fn (string $wire): bool => str_ends_with($wire, 'slept')));
    }

    public function test_a_suspended_request_asking_to_close_closes_after_its_response(): void
    {
        $client = $this->connect(self::suspending(...));

        fwrite($client, "GET / HTTP/1.1\r\nHost: a\r\nConnection: close\r\n\r\n");
        $wire = self::readUntil($client, static fn (string $wire, bool $closed): bool => $closed);

        self::assertStringEndsWith("Connection: close\r\n\r\n/", $wire);
        self::assertTrue($this->connection?->isGone());
    }

    /**
     * The server stopping while a streamed response's emitter waits, after
     * its head went out kept-alive: the body is finished, and the
     * connection closes after it, though only the server, not this
     * connection, was told to stop.
     */
    public function test_a_stream_finishing_after_the_server_stopped_closes_after_its_body(): void
    {
        $client = $this->connect(static fn (): ResponseInterface => new StreamedResponse(new Response(200), static function (ResponseWriter $writer): void {
            $writer->write('first');
            Timer::delay(0.05);
            $writer->write('last');
        }));

        fwrite($client, "GET / HTTP/1.1\r\nHost: a\r\n\r\n");
        self::readUntil($client, static fn (string $wire): bool => str_contains($wire, 'first'));
        self::assertTrue($this->server?->stop(0.0));
        $wire = self::readUntil($client, static fn (string $wire, bool $closed): bool => $closed);

        self::assertStringEndsWith("4\r\nlast\r\n0\r\n\r\n", $wire);
        self::assertTrue($this->connection?->isGone());
    }

    public function test_a_connection_stopped_while_its_request_waits_closes_after_the_response(): void
    {
        $client = $this->connect(self::suspending(...));

        fwrite($client, "GET /drained HTTP/1.1\r\nHost: a\r\n\r\n");
        self::wait(0.01);
        $this->connection?->stop();
        self::assertFalse($this->connection?->isGone(), 'a connection with a request in flight closed before its response');
        $wire = self::readUntil($client, static fn (string $wire, bool $closed): bool => $closed);

        self::assertStringEndsWith("Connection: close\r\n\r\n/drained", $wire);
    }

    public function test_a_request_pipelined_behind_a_suspended_one_is_answered_after_it(): void
    {
        $client = $this->connect(self::suspending(...));

        fwrite($client, "GET /one HTTP/1.1\r\nHost: a\r\n\r\nGET /two HTTP/1.1\r\nHost: a\r\n\r\n");
        $wire = self::readUntil($client, static fn (string $wire): bool => str_ends_with($wire, '/two'));

        self::assertSame(2, $this->handled);
        self::assertStringContainsString("keep-alive\r\n\r\n/oneHTTP/1.1 200 OK\r\n", $wire);
    }

    public function test_a_connection_idle_after_a_suspended_request_closes_once_past_the_timeout(): void
    {
        $client = $this->connect(self::suspending(...));

        fwrite($client, "GET / HTTP/1.1\r\nHost: a\r\n\r\n");
        self::readUntil($client, static fn (string $wire): bool => str_ends_with($wire, "\r\n\r\n/"));
        $this->connection?->expire(microtime(true));
        self::assertFalse($this->connection?->isGone(), 'the connection expired before its idle timeout');

        self::wait(self::IDLE_TIMEOUT + 0.05);
        $this->connection?->expire(microtime(true));
        self::readUntil($client, static fn (string $wire, bool $closed): bool => $wire === '' && $closed);
    }

    public function test_a_request_arriving_after_a_suspended_one_finished_is_answered(): void
    {
        $client = $this->connect(self::suspending(...));

        fwrite($client, "GET /first HTTP/1.1\r\nHost: a\r\n\r\n");
        self::readUntil($client, static fn (string $wire): bool => str_ends_with($wire, '/first'));
        self::wait(0.02);
        fwrite($client, "GET /later HTTP/1.1\r\nHost: a\r\n\r\n");

        self::assertStringEndsWith("keep-alive\r\n\r\n/later", self::readUntil($client, static fn (string $wire): bool => str_ends_with($wire, '/later')));
        self::assertSame(2, $this->handled);
    }

    /**
     * A suspended request whose response the socket cannot take at once:
     * the idle timeout does not apply while the rest waits, the rest
     * drains as the client reads, and the connection then serves the
     * client's next request.
     */
    public function test_a_suspended_requests_unsent_output_drains_before_the_next_request(): void
    {
        $body = str_repeat('c', 4 * 1024 * 1024);
        $client = $this->connect(static function (ServerRequestInterface $request) use ($body): ResponseInterface {
            Timer::delay(0.01);

            return new Response(200, [], $request->getUri()->getPath() === '/big' ? $body : 'small');
        });

        // So one read takes what the socket holds, not one 8 KiB chunk.
        stream_set_chunk_size($client, 1_048_576);
        fwrite($client, "GET /big HTTP/1.1\r\nHost: a\r\n\r\n");
        // Take what the socket holds halfway, so the server writes more and
        // the write timeout counts from there, then wait past the idle
        // timeout: the response is still being written, so the connection
        // is not idle.
        self::wait(self::IDLE_TIMEOUT / 2);
        $wire = (string) fread($client, 1_048_576);
        self::wait(self::IDLE_TIMEOUT / 2 + 0.05);
        $this->connection?->expire(microtime(true));
        self::assertFalse($this->connection?->isGone(), 'the idle timeout closed a connection still writing its response');
        $wire .= self::readUntil($client, static fn (string $rest): bool => str_ends_with($wire . $rest, $body), 10.0);
        self::assertStringContainsString("Content-Length: 4194304\r\nConnection: keep-alive\r\n\r\n", $wire);

        fwrite($client, "GET /small HTTP/1.1\r\nHost: a\r\n\r\n");
        self::assertStringEndsWith("\r\n\r\nsmall", self::readUntil($client, static fn (string $wire): bool => str_ends_with($wire, 'small')));
    }

    /**
     * The emitter runs on the Fiber the request was dispatched on, so
     * what dispatch opened serves the emitter; any other Fiber is
     * refused.
     */
    public function test_the_emitter_runs_on_the_dispatch_fiber_and_may_use_what_dispatch_opened(): void
    {
        $fibers = [];
        $registry = null;
        $client = $this->connect(static function () use (&$fibers, &$registry): ResponseInterface {
            $fibers['dispatch'] = Fiber::getCurrent();
            $registry = EntityManagerRegistry::create(OrmFactoryRegistry::create([], MetadataRegistry::fromClasses([])));

            return new StreamedResponse(new Response(200), static function (ResponseWriter $writer) use (&$fibers, &$registry): void {
                $fibers['emitter'] = Fiber::getCurrent();

                try {
                    $registry?->manager('none');
                } catch (InvalidArgumentException) {
                    // Past the Fiber check: this Fiber owns the registry,
                    // which merely has no such connection.
                    $writer->write('owner');
                }
            });
        });

        fwrite($client, "GET / HTTP/1.1\r\nHost: a\r\n\r\n");
        $wire = self::readUntil($client, static fn (string $wire): bool => str_ends_with($wire, "0\r\n\r\n"));

        self::assertStringContainsString("Transfer-Encoding: chunked\r\n", $wire);
        self::assertStringEndsWith("\r\n\r\n5\r\nowner\r\n0\r\n\r\n", $wire);
        self::assertInstanceOf(Fiber::class, $fibers['dispatch'] ?? null);
        self::assertSame($fibers['dispatch'], $fibers['emitter'] ?? null);
        self::assertInstanceOf(EntityManagerRegistry::class, $registry);

        $this->expectException(CrossFiberAccessException::class);
        (new Fiber(static fn () => $registry->manager('none')))->start();
    }

    public function test_a_client_that_leaves_during_the_handler_is_reported_gone(): void
    {
        $gone = null;
        $client = $this->connect(static function (ServerRequestInterface $request, ClientConnectionInterface $connection) use (&$gone): ResponseInterface {
            Timer::delay(0.1);
            $gone = $connection->isGone();

            return new Response(200);
        });

        fwrite($client, "GET / HTTP/1.1\r\nHost: a\r\n\r\n");
        fclose($client);
        self::wait(0.3);

        self::assertTrue($gone);
    }

    public function test_an_expecting_client_is_told_to_continue_and_its_body_is_read(): void
    {
        $client = $this->connect(static fn (ServerRequestInterface $request): ResponseInterface => new Response(200, [], (string) $request->getBody()));

        fwrite($client, "POST / HTTP/1.1\r\nHost: a\r\nExpect: 100-continue\r\nContent-Length: 5\r\n\r\n");
        self::assertSame("HTTP/1.1 100 Continue\r\n\r\n", self::readUntil($client, static fn (string $wire): bool => str_ends_with($wire, "\r\n\r\n")));
        fwrite($client, 'hello');

        self::assertStringEndsWith("\r\n\r\nhello", self::readUntil($client, static fn (string $wire): bool => str_ends_with($wire, 'hello')));
    }

    public function test_head_keeps_the_length_and_sends_no_body_and_http_1_0_closes(): void
    {
        $client = $this->connect(static fn (): ResponseInterface => new Response(200, [], 'hello world'));

        fwrite($client, "HEAD / HTTP/1.0\r\n\r\n");
        $wire = self::readUntil($client, static fn (string $wire, bool $ended): bool => $ended);

        self::assertStringContainsString("Content-Length: 11\r\nConnection: close\r\n\r\n", $wire);
        self::assertStringEndsWith("\r\n\r\n", $wire);
    }

    public function test_the_health_path_answers_without_the_handler(): void
    {
        $client = $this->connect(static fn (): ResponseInterface => new Response(500));

        fwrite($client, "GET /__kinetis/health HTTP/1.1\r\nHost: a\r\n\r\n");

        self::assertStringStartsWith('HTTP/1.1 204 No Content', self::readUntil($client, static fn (string $wire): bool => str_ends_with($wire, "\r\n\r\n")));
        self::assertSame(0, $this->handled);
    }

    public function test_a_host_port_no_uri_can_hold_is_a_400_before_the_handler(): void
    {
        $client = $this->connect(static fn (): ResponseInterface => new Response(200));

        fwrite($client, "GET / HTTP/1.1\r\nHost: example.com:99999\r\n\r\n");

        self::assertStringStartsWith('HTTP/1.1 400 Bad Request', self::readUntil($client, static fn (string $wire): bool => str_ends_with($wire, '}')));
        self::assertSame(0, $this->handled);
    }

    /**
     * A head that arrives over several reads is answered once, when its
     * last byte is in.
     */
    public function test_a_head_split_across_reads_is_answered_once_it_is_whole(): void
    {
        $client = $this->connect(static fn (): ResponseInterface => PlainTextResponse::create('whole'));

        foreach (["GET /a HT", "TP/1.1\r\nHo", "st: a\r\n"] as $piece) {
            fwrite($client, $piece);
            self::wait(0.02);
            self::assertSame('', (string) fread($client, 1024), 'nothing is answered before the head ends');
        }

        fwrite($client, "\r\n");

        self::assertStringEndsWith("\r\n\r\nwhole", self::readUntil($client, static fn (string $wire): bool => str_ends_with($wire, 'whole')));
        self::assertSame(1, $this->handled);
    }

    /**
     * A BufferedResponse is written with the body it carries when it is
     * written: one a middleware replaced, wrote to or read to its end.
     */
    public function test_a_buffered_response_is_written_with_the_body_it_carries(): void
    {
        $client = $this->connect(static function (ServerRequestInterface $request): ResponseInterface {
            $response = PlainTextResponse::create('original');

            return match ($request->getUri()->getPath()) {
                '/replaced' => $response->withBody(new StringStream('replaced')),
                '/written' => (static function (ResponseInterface $response): ResponseInterface {
                    $response->getBody()->seek(0, \SEEK_END);
                    $response->getBody()->write('+more');

                    return $response;
                })($response),
                '/read' => (static function (ResponseInterface $response): ResponseInterface {
                    $response->getBody()->getContents();

                    return $response;
                })($response),
                default => $response,
            };
        });

        foreach (['/as-built' => 'original', '/replaced' => 'replaced', '/written' => 'original+more', '/read' => 'original'] as $path => $body) {
            fwrite($client, "GET {$path} HTTP/1.1\r\nHost: a\r\n\r\n");
            $wire = self::readUntil($client, static fn (string $wire): bool => str_ends_with($wire, "\r\n\r\n{$body}"));

            self::assertStringContainsString('Content-Length: ' . \strlen($body) . "\r\n", $wire, $path);
        }
    }

    /**
     * A client that closes while its response is still being written
     * closes only its own connection; the server serves the next one.
     */
    public function test_a_client_that_closes_mid_response_leaves_the_server_serving(): void
    {
        $body = str_repeat('c', 4 * 1024 * 1024);
        $connections = [];
        $client = $this->connect(static function (ServerRequestInterface $request, ClientConnectionInterface $connection) use ($body, &$connections): ResponseInterface {
            $connections[] = $connection;

            return PlainTextResponse::create($request->getUri()->getPath() === '/big' ? $body : 'next');
        });

        fwrite($client, "GET /big HTTP/1.1\r\nHost: a\r\n\r\n");
        self::readUntil($client, static fn (string $wire): bool => \strlen($wire) > 65_536);
        self::assertFalse($connections[0]->isGone(), 'the response is still being written');
        fclose($client);
        self::wait(0.05);
        self::assertTrue($connections[0]->isGone(), 'the client left mid-response');

        $next = $this->connect(static fn (): ResponseInterface => PlainTextResponse::create('unused'));
        fwrite($next, "GET /next HTTP/1.1\r\nHost: a\r\n\r\n");

        self::assertStringEndsWith("\r\n\r\nnext", self::readUntil($next, static fn (string $wire): bool => str_ends_with($wire, 'next')));
        self::assertSame(2, $this->handled);
    }

    /**
     * A response larger than the socket takes at once is written as the
     * client reads it, and the request pipelined behind it is started
     * only once it has gone, then answered in order.
     */
    public function test_a_response_the_socket_cannot_take_at_once_is_finished_before_the_next_pipelined_request(): void
    {
        $body = str_repeat('a', 4 * 1024 * 1024);
        $started = [];
        $client = $this->connect(static function (ServerRequestInterface $request) use ($body, &$started): ResponseInterface {
            $started[] = $request->getUri()->getPath();

            return new Response(200, [], $request->getUri()->getPath() === '/big' ? $body : 'small');
        });

        fwrite($client, "GET /big HTTP/1.1\r\nHost: a\r\n\r\nGET /small HTTP/1.1\r\nHost: a\r\n\r\n");
        self::wait(0.05);
        self::assertSame(['/big'], $started, 'the pipelined request waits for the unsent response');

        $wire = self::readUntil($client, static fn (string $wire): bool => str_ends_with($wire, 'small'), 10.0);

        self::assertSame(['/big', '/small'], $started);
        self::assertStringContainsString("Content-Length: 4194304\r\nConnection: keep-alive\r\n\r\n{$body}HTTP/1.1 200 OK\r\n", $wire);
        self::assertStringEndsWith("Content-Length: 5\r\nConnection: keep-alive\r\n\r\nsmall", $wire);
    }

    /**
     * A streamed body written faster than the client reads suspends its
     * emitter past the outbox limit and resumes it as the client takes
     * the bytes, which all arrive in order.
     */
    public function test_a_streamed_body_past_the_outbox_limit_waits_for_the_client_and_arrives_whole(): void
    {
        $pieces = 64;
        $piece = str_repeat('b', Connection::OUTBOX_BYTES);
        $client = $this->connect(static fn (): ResponseInterface => new StreamedResponse(new Response(200), static function (ResponseWriter $writer) use ($pieces, $piece): void {
            for ($i = 0; $i < $pieces; $i++) {
                $writer->write($piece);
            }
        }));

        fwrite($client, "GET / HTTP/1.1\r\nHost: a\r\n\r\n");
        $wire = self::readUntil($client, static fn (string $wire): bool => str_ends_with($wire, "\r\n0\r\n\r\n"), 10.0);
        $body = substr($wire, strpos($wire, "\r\n\r\n") + 4);

        self::assertSame(str_repeat(dechex(\strlen($piece)) . "\r\n{$piece}\r\n", $pieces) . "0\r\n\r\n", $body);
    }

    /**
     * @return iterable<string, array{Closure(ResponseInterface): ResponseInterface}>
     */
    public static function responseEdits(): iterable
    {
        yield 'as constructed' => [static fn (ResponseInterface $r): ResponseInterface => $r];
        yield 'a header replaced, moving it last' => [static fn (ResponseInterface $r): ResponseInterface => $r->withHeader('x-multi', ['c ', ' d'])];
        yield 'a header appended in place' => [static fn (ResponseInterface $r): ResponseInterface => $r->withAddedHeader('CONTENT-TYPE', 'charset=utf-8')->withAddedHeader('X-New', 7)];
        yield 'a header removed' => [static fn (ResponseInterface $r): ResponseInterface => $r->withoutHeader('x-MULTI')];
        yield 'a date of its own' => [static fn (ResponseInterface $r): ResponseInterface => $r->withHeader('date', 'Thu, 01 Jan 1970 00:00:00 GMT')];
        yield 'a status with its own reason' => [static fn (ResponseInterface $r): ResponseInterface => $r->withStatus(299, 'Fine')];
        yield 'a status with the default reason' => [static fn (ResponseInterface $r): ResponseInterface => $r->withStatus(418)];
        yield 'security headers added' => [static fn (ResponseInterface $r): ResponseInterface => new SecurityHeadersMiddleware(new Config([
            'SECURITY_CSP' => "default-src 'self'",
            'SECURITY_HSTS_MAX_AGE' => '60',
        ]))->process(new ServerRequest('GET', '/'), new CallableRequestHandler(static fn (): ResponseInterface => $r))];
    }

    /**
     * A BufferedResponse and a Nyholm response built by the same calls go
     * out as the same bytes, the framing headers the application set
     * replaced by this server's.
     *
     * @param Closure(ResponseInterface): ResponseInterface $edit
     */
    #[DataProvider('responseEdits')]
    public function test_a_buffered_response_is_written_as_the_same_bytes_as_a_nyholm_one(Closure $edit): void
    {
        $headers = [
            'Content-Type' => 'text/plain',
            'X-Multi' => ['a', 'b'],
            'content-length' => '99',
            'Connection' => 'keep-alive',
            'x-frame-options' => 'SAMEORIGIN',
        ];
        $client = $this->connect(static fn (ServerRequestInterface $request): ResponseInterface => $edit(
            $request->getUri()->getPath() === '/native' ? new BufferedResponse(200, $headers, 'body') : new Response(200, $headers, 'body'),
        ));

        fwrite($client, "GET /nyholm HTTP/1.1\r\nHost: a\r\n\r\n");
        $nyholm = self::readUntil($client, static fn (string $wire): bool => str_ends_with($wire, 'body'));
        fwrite($client, "GET /native HTTP/1.1\r\nHost: a\r\n\r\n");
        $native = self::readUntil($client, static fn (string $wire): bool => str_ends_with($wire, 'body'));

        self::assertStringContainsString("\r\nContent-Length: 4\r\nConnection: keep-alive\r\n\r\nbody", $nyholm);
        self::assertSame($nyholm, $native);
    }

    /**
     * @return iterable<string, array{Closure(): ResponseInterface, Closure(): ResponseInterface}>
     */
    public static function factories(): iterable
    {
        $caller = ['X-B' => '2', 'content-type' => 'text/csv', 'Connection' => 'close', 'X-A' => ' 1 '];

        foreach (['no caller headers' => [], 'caller headers' => $caller] as $label => $headers) {
            $text = array_filter($headers, static fn (string $name): bool => strcasecmp($name, 'Content-Type') !== 0, \ARRAY_FILTER_USE_KEY);

            yield "plain text, {$label}" => [
                static fn (): ResponseInterface => PlainTextResponse::create('body', 200, $headers),
                static fn (): ResponseInterface => new Response(200, [...$text, 'Content-Type' => 'text/plain; charset=utf-8'], 'body'),
            ];
            yield "json, {$label}" => [
                static fn (): ResponseInterface => JsonResponse::create('body', 201, $headers),
                static fn (): ResponseInterface => new Response(201, [...$text, 'Content-Type' => 'application/json'], '"body"'),
            ];
            yield "html, {$label}" => [
                static fn (): ResponseInterface => HtmlResponse::create('body', 200, $headers),
                static fn (): ResponseInterface => (new Response(200, $headers, 'body'))->withHeader('Content-Type', 'text/html; charset=utf-8'),
            ];
        }
    }

    /**
     * A factory's response, as built and after SecurityHeadersMiddleware,
     * goes out as the bytes the Nyholm response the same calls used to
     * build goes out as.
     *
     * @param Closure(): ResponseInterface $factory
     * @param Closure(): ResponseInterface $nyholm
     */
    #[DataProvider('factories')]
    public function test_a_factory_response_is_written_as_the_same_bytes_as_the_nyholm_one(Closure $factory, Closure $nyholm): void
    {
        $middleware = new SecurityHeadersMiddleware(new Config(['SECURITY_CSP' => "default-src 'self'", 'SECURITY_HSTS_MAX_AGE' => '60']));
        $handler = static function (ServerRequestInterface $request) use ($factory, $nyholm, $middleware): ResponseInterface {
            $response = str_starts_with($request->getUri()->getPath(), '/factory') ? $factory : $nyholm;

            return str_ends_with($request->getUri()->getPath(), '/secured')
                ? $middleware->process($request, new CallableRequestHandler(static fn (): ResponseInterface => $response()))
                : $response();
        };
        $wires = [];

        // A connection each: a caller's own Connection: close ends one.
        foreach (['/nyholm', '/factory', '/nyholm/secured', '/factory/secured'] as $path) {
            $client = $this->connect($handler);
            fwrite($client, "GET {$path} HTTP/1.1\r\nHost: a\r\n\r\n");
            $wires[$path] = self::readUntil($client, static fn (string $wire): bool => str_ends_with($wire, 'body') || str_ends_with($wire, '"body"'));
        }

        self::assertSame($wires['/nyholm'], $wires['/factory']);
        self::assertSame($wires['/nyholm/secured'], $wires['/factory/secured']);
        self::assertStringContainsString("\r\nX-Content-Type-Options: nosniff\r\n", $wires['/factory/secured']);
    }

    /**
     * A response of any other PSR-7 implementation still receives every
     * security header and is written through the generic path.
     */
    public function test_a_foreign_response_gets_every_security_header_and_is_written_whole(): void
    {
        $middleware = new SecurityHeadersMiddleware(new Config([
            'SECURITY_CSP' => "default-src 'self'",
            'SECURITY_PERMISSIONS_POLICY' => 'camera=()',
            'SECURITY_HSTS_MAX_AGE' => '60',
            'SECURITY_COOP' => 'same-origin',
            'SECURITY_CORP' => 'same-origin',
            'SECURITY_COEP' => 'require-corp',
        ]));
        $client = $this->connect(static fn (ServerRequestInterface $request): ResponseInterface => $middleware->process(
            $request,
            new CallableRequestHandler(static fn (): ResponseInterface => new Response(200, ['X-Frame-Options' => 'SAMEORIGIN'], 'body')),
        ));

        fwrite($client, "GET / HTTP/1.1\r\nHost: a\r\n\r\n");
        $wire = self::readUntil($client, static fn (string $wire): bool => str_ends_with($wire, 'body'));

        self::assertMatchesRegularExpression(
            "~^HTTP/1\\.1 200 OK\r\nX-Frame-Options: SAMEORIGIN\r\nX-Content-Type-Options: nosniff\r\nReferrer-Policy: strict-origin-when-cross-origin\r\n"
            . "Content-Security-Policy: default-src 'self'\r\nPermissions-Policy: camera=\\(\\)\r\nStrict-Transport-Security: max-age=60; includeSubDomains\r\n"
            . "Cross-Origin-Opener-Policy: same-origin\r\nCross-Origin-Resource-Policy: same-origin\r\nCross-Origin-Embedder-Policy: require-corp\r\n"
            . "Date: [^\r]+ GMT\r\nContent-Length: 4\r\nConnection: keep-alive\r\n\r\nbody$~D",
            $wire,
        );
    }

    /**
     * @return iterable<string, array{Closure(): ResponseInterface, string, 2?: Closure(ResponseInterface): ResponseInterface}>
     */
    public static function securedResponses(): iterable
    {
        $defaults = "X-Content-Type-Options: nosniff\r\nX-Frame-Options: DENY\r\nReferrer-Policy: strict-origin-when-cross-origin\r\n";

        yield 'a factory response' => [
            static fn (): ResponseInterface => PlainTextResponse::create('Hello, World!'),
            "HTTP/1.1 200 OK\r\nContent-Type: text/plain; charset=utf-8\r\n{$defaults}DATE\r\nContent-Length: 13\r\nConnection: keep-alive\r\n\r\nHello, World!",
        ];
        yield 'a json response' => [
            static fn (): ResponseInterface => JsonResponse::create(['message' => 'Hello, World!']),
            "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\n{$defaults}DATE\r\nContent-Length: 27\r\nConnection: keep-alive\r\n\r\n{\"message\":\"Hello, World!\"}",
        ];
        yield 'a response setting a security header itself' => [
            static fn (): ResponseInterface => PlainTextResponse::create('x', 200, ['x-frame-options' => 'SAMEORIGIN']),
            "HTTP/1.1 200 OK\r\nx-frame-options: SAMEORIGIN\r\nContent-Type: text/plain; charset=utf-8\r\n"
            . "X-Content-Type-Options: nosniff\r\nReferrer-Policy: strict-origin-when-cross-origin\r\nDATE\r\nContent-Length: 1\r\nConnection: keep-alive\r\n\r\nx",
        ];
        yield 'a custom reason phrase' => [
            static fn (): ResponseInterface => PlainTextResponse::create('x')->withStatus(200, 'Fine'),
            "HTTP/1.1 200 Fine\r\nContent-Type: text/plain; charset=utf-8\r\n{$defaults}DATE\r\nContent-Length: 1\r\nConnection: keep-alive\r\n\r\nx",
        ];
        yield 'a header set after the defaults' => [
            static fn (): ResponseInterface => PlainTextResponse::create('x'),
            "HTTP/1.1 200 OK\r\nContent-Type: text/plain; charset=utf-8\r\nX-Content-Type-Options: nosniff\r\nReferrer-Policy: strict-origin-when-cross-origin\r\n"
            . "X-Frame-Options: SAMEORIGIN\r\nDATE\r\nContent-Length: 1\r\nConnection: keep-alive\r\n\r\nx",
            static fn (ResponseInterface $secured): ResponseInterface => $secured->withHeader('X-Frame-Options', 'SAMEORIGIN'),
        ];
        yield 'connection close' => [
            static fn (): ResponseInterface => PlainTextResponse::create('x', 200, ['Connection' => 'close']),
            "HTTP/1.1 200 OK\r\nContent-Type: text/plain; charset=utf-8\r\n{$defaults}DATE\r\nContent-Length: 1\r\nConnection: close\r\n\r\nx",
        ];
        yield 'connection close among other options' => [
            static fn (): ResponseInterface => PlainTextResponse::create('x', 200, ['connection' => 'keep-alive, Close']),
            "HTTP/1.1 200 OK\r\nContent-Type: text/plain; charset=utf-8\r\n{$defaults}DATE\r\nContent-Length: 1\r\nConnection: close\r\n\r\nx",
        ];
        yield 'connection close set after the defaults' => [
            static fn (): ResponseInterface => PlainTextResponse::create('x'),
            "HTTP/1.1 200 OK\r\nContent-Type: text/plain; charset=utf-8\r\n{$defaults}DATE\r\nContent-Length: 1\r\nConnection: close\r\n\r\nx",
            static fn (ResponseInterface $secured): ResponseInterface => $secured->withHeader('CONNECTION', 'close'),
        ];
        yield 'a date of its own' => [
            static fn (): ResponseInterface => PlainTextResponse::create('x', 200, ['date' => 'Thu, 01 Jan 1970 00:00:00 GMT']),
            "HTTP/1.1 200 OK\r\ndate: Thu, 01 Jan 1970 00:00:00 GMT\r\nContent-Type: text/plain; charset=utf-8\r\n{$defaults}Content-Length: 1\r\nConnection: keep-alive\r\n\r\nx",
        ];
    }

    /**
     * A response through the default SecurityHeadersMiddleware goes out
     * as these exact bytes: the status line, every header in its order,
     * and the body, $after applied to what the middleware returned.
     * `DATE` stands for the server's `Date` line.
     *
     * @param Closure(): ResponseInterface $response
     * @param (Closure(ResponseInterface): ResponseInterface)|null $after
     */
    #[DataProvider('securedResponses')]
    public function test_a_secured_response_is_written_as_these_exact_bytes(Closure $response, string $expected, ?Closure $after = null): void
    {
        $middleware = new SecurityHeadersMiddleware(new Config([]));
        $client = $this->connect(static function (ServerRequestInterface $request) use ($middleware, $response, $after): ResponseInterface {
            $secured = $middleware->process($request, new CallableRequestHandler(static fn (): ResponseInterface => $response()));

            return $after === null ? $secured : $after($secured);
        });

        fwrite($client, "GET / HTTP/1.1\r\nHost: a\r\n\r\n");
        $wire = self::readUntil($client, static fn (string $wire): bool => str_ends_with($wire, "\r\n\r\n" . substr($expected, strpos($expected, "\r\n\r\n") + 4)));

        self::assertSame($expected, (string) preg_replace("~\r\nDate: [^\r]+ GMT\r\n~", "\r\nDATE\r\n", $wire));
    }

    /**
     * The cached status line follows the reason phrase a response
     * carries.
     */
    public function test_each_response_is_written_with_its_own_reason_phrase(): void
    {
        $client = $this->connect(static fn (ServerRequestInterface $request): ResponseInterface => new Response(200, [], 'x', '1.1', $request->getUri()->getQuery() === '' ? null : $request->getUri()->getQuery()));
        $lines = [];

        foreach (['', 'Fine', '', 'Fine'] as $reason) {
            fwrite($client, "GET /?{$reason} HTTP/1.1\r\nHost: a\r\n\r\n");
            $lines[] = strstr(self::readUntil($client, static fn (string $wire): bool => str_ends_with($wire, "\r\n\r\nx")), "\r\n", true);
        }

        self::assertSame(['HTTP/1.1 200 OK', 'HTTP/1.1 200 Fine', 'HTTP/1.1 200 OK', 'HTTP/1.1 200 Fine'], $lines);
    }

    /**
     * A reason phrase the application chose is written but never kept:
     * the worker's status-line cache holds only default phrases.
     */
    public function test_a_custom_reason_phrase_is_not_kept_in_the_status_line_cache(): void
    {
        $client = $this->connect(static function (ServerRequestInterface $request): ResponseInterface {
            $reason = $request->getUri()->getQuery();

            return str_starts_with($request->getUri()->getPath(), '/native')
                ? PlainTextResponse::create('x', 201)->withStatus(201, $reason)
                : new Response(200, [], 'x', '1.1', $reason === '' ? null : $reason);
        });
        $lines = [];

        foreach (['/?Fine', '/?', '/?Fine', '/native?Made', '/native?', '/native?Made'] as $target) {
            fwrite($client, "GET {$target} HTTP/1.1\r\nHost: a\r\n\r\n");
            $lines[] = strstr(self::readUntil($client, static fn (string $wire): bool => str_ends_with($wire, "\r\n\r\nx")), "\r\n", true);
        }

        self::assertSame(
            ['HTTP/1.1 200 Fine', 'HTTP/1.1 200 OK', 'HTTP/1.1 200 Fine', 'HTTP/1.1 201 Made', 'HTTP/1.1 201 Created', 'HTTP/1.1 201 Made'],
            $lines,
        );
        self::assertSame(
            [200 => ['OK', "HTTP/1.1 200 OK\r\n"], 201 => ['Created', "HTTP/1.1 201 Created\r\n"]],
            (new \ReflectionProperty(Server::class, 'statusLines'))->getValue($this->server),
        );
    }

    /**
     * @param Closure(ServerRequestInterface, ClientConnectionInterface): ResponseInterface $handler
     *
     * @return resource the client's end of a new connection
     */
    private function connect(Closure $handler)
    {
        if ($this->server === null) {
            [$this->supervisor, $channel] = self::pair();
            $handled = &$this->handled;
            $this->server = new Server(
                static function (ServerRequestInterface $request, ClientConnectionInterface $connection) use ($handler, &$handled): ResponseInterface {
                    $handled++;

                    return $handler($request, $connection);
                },
                self::CEILING,
                TrustedProxies::fromList([]),
                new DispatchChannel($channel, static function (): void {}),
                100,
                self::IDLE_TIMEOUT,
                self::WRITE_TIMEOUT,
            );
        }

        [$server, $client] = self::pair();
        stream_set_blocking($server, false);
        stream_set_read_buffer($server, 0);
        $this->connection = new Connection($this->server, $server);
        stream_set_blocking($client, false);
        $this->clients[] = $client;

        return $client;
    }

    /** A handler that waits on the loop, so its request finishes off the read callback, then answers with its path. */
    private static function suspending(ServerRequestInterface $request): ResponseInterface
    {
        Timer::delay(0.02);

        return new Response(200, [], $request->getUri()->getPath());
    }

    /**
     * @return array{resource, resource}
     */
    private static function pair(): array
    {
        $pair = stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        self::assertIsArray($pair);

        return $pair;
    }

    /**
     * Runs the loop until what $client has received satisfies $done.
     *
     * @param resource $client
     * @param Closure(string, bool): bool $done given the bytes so far and whether the server closed
     */
    private static function readUntil($client, Closure $done, float $timeout = 2.0): string
    {
        $wire = '';
        $deadline = microtime(true) + $timeout;

        while (microtime(true) < $deadline) {
            self::wait(0.005);
            $wire .= (string) fread($client, 1_048_576);
            $ended = feof($client);

            if ($done($wire, $ended)) {
                return $wire;
            }

            if ($ended) {
                break;
            }
        }

        self::fail("The expected response did not arrive:\n{$wire}");
    }

    private static function wait(float $seconds): void
    {
        $suspension = EventLoop::getSuspension();
        EventLoop::delay($seconds, static fn () => $suspension->resume());
        $suspension->suspend();
    }
}
