<?php

declare(strict_types=1);

namespace Kinetis\AmphpAdapter\Tests;

use Amp\ByteStream\ClosedException;
use Amp\Http\Server\Request;
use Amp\Http\Server\Response as AmphpResponse;
use Amp\Pipeline\DisposedException;
use Closure;
use Fiber;
use InvalidArgumentException;
use Kinetis\AmphpAdapter\AmphpAdapter;
use Kinetis\ProcessSupervisor\ServerConfig;
use Kinetis\AmphpAdapter\Tests\Fixtures\FakeClient;
use Kinetis\AmphpAdapter\Tests\Support\InheritedServerSocketFactory;
use Kinetis\Container\AppScope;
use Kinetis\Container\RequestScope;
use Kinetis\Http\StreamedResponse;
use Kinetis\Http\StreamScopeLease;
use Kinetis\Http\TrustedProxies;
use Kinetis\Orm\EntityManagerRegistry;
use Kinetis\Orm\Exception\CrossFiberAccessException;
use Kinetis\Orm\Metadata\MetadataRegistry;
use Kinetis\Orm\OrmFactoryRegistry;
use Kinetis\Persistence\Driver\FiberTransactions;
use Kinetis\Persistence\Exception\TransactionException;
use Kinetis\Runtime\ClientConnectionInterface;
use Kinetis\Runtime\Exception\ClientGoneException;
use Kinetis\Runtime\ResponseWriter;
use Kinetis\Runtime\RuntimeAdapterInterface;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\Uri;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Revolt\EventLoop;
use RuntimeException;

use function Amp\async;

/**
 * What AmphpAdapter::respond() does with one request, against a
 * fabricated amphp request; the conformance suite drives the same path
 * through a real server.
 */
final class AmphpAdapterTest extends TestCase
{
    public function test_it_never_collects_cycles_after_a_request(): void
    {
        self::assertFalse(self::adapter()->collectsCyclesAfterRequest());
    }

    public function test_the_request_reaches_the_handler_as_the_client_sent_it(): void
    {
        $seen = null;
        $client = new FakeClient('203.0.113.9', 50_123);

        self::adapter()->respond(
            new Request($client, 'POST', new Uri('http://example.com:8080/users/42?tag=a+b&tag=c'), [
                'Host' => 'example.com',
                'X-Dup' => ['first', 'second'],
                'Cookie' => ['a=1; b=x%20y', 'a=2'],
            ], 'payload'),
            static function (ServerRequestInterface $request) use (&$seen): ResponseInterface {
                $seen = $request;
                $seen->getBody()->getContents();

                return new Response(204);
            },
        );

        self::assertInstanceOf(ServerRequestInterface::class, $seen);
        self::assertSame('POST', $seen->getMethod());
        self::assertSame('/users/42?tag=a+b&tag=c', $seen->getRequestTarget());
        self::assertSame('http', $seen->getUri()->getScheme());
        self::assertSame('example.com', $seen->getUri()->getHost());
        self::assertNull($seen->getUri()->getPort(), 'the authority is the Host header, not the listener port');
        self::assertSame(['tag' => 'c'], $seen->getQueryParams());
        self::assertSame('first, second', $seen->getHeaderLine('X-Dup'));
        self::assertSame('a=1; b=x%20y; a=2', $seen->getHeaderLine('Cookie'));
        self::assertSame(['a' => '1', 'b' => 'x y'], $seen->getCookieParams());
        self::assertSame('203.0.113.9', $seen->getServerParams()['REMOTE_ADDR'] ?? null);
    }

    /**
     * @return iterable<string, array{string, Uri, array<string, string|list<string>>, string, array<string, mixed>, array<string, string>}>
     */
    public static function requestLines(): iterable
    {
        yield 'a path alone' => ['GET', new Uri('http://example.com:8080/plaintext'), ['Host' => 'example.com:8080'], '/plaintext', [], []];
        yield 'a query and cookies' => [
            'GET',
            new Uri('http://example.com/search?q=a+b&tag%5B%5D=x&tag%5B%5D=y'),
            ['Host' => 'example.com', 'Cookie' => 'sid=abc'],
            '/search?q=a+b&tag%5B%5D=x&tag%5B%5D=y',
            ['q' => 'a b', 'tag' => ['x', 'y']],
            ['sid' => 'abc'],
        ];
        // amphp parses `OPTIONS *` into an empty path; the target is `*`,
        // as SAPIs report it.
        yield 'asterisk-form' => ['OPTIONS', new Uri('http://example.com'), ['Host' => 'example.com'], '*', [], []];
    }

    /**
     * @param array<string, string|list<string>> $headers
     * @param array<string, mixed> $query
     * @param array<string, string> $cookies
     */
    #[DataProvider('requestLines')]
    public function test_the_request_target_query_and_cookies_are_those_of_the_request_line(
        string $method,
        Uri $uri,
        array $headers,
        string $target,
        array $query,
        array $cookies,
    ): void {
        $seen = null;
        $before = time();

        self::adapter()->respond(new Request(new FakeClient(), $method, $uri, $headers), static function (ServerRequestInterface $request) use (&$seen): ResponseInterface {
            $seen = $request;

            return new Response(204);
        });

        self::assertInstanceOf(ServerRequestInterface::class, $seen);
        self::assertSame($target, $seen->getRequestTarget());
        self::assertSame($target, $seen->getServerParams()['REQUEST_URI'] ?? null);
        self::assertSame($query, $seen->getQueryParams());
        self::assertSame($cookies, $seen->getCookieParams());
        self::assertSame([], $seen->getAttributes());
        self::assertSame('1.1', $seen->getProtocolVersion());
        self::assertSame('', (string) $seen->getBody());

        $time = $seen->getServerParams()['REQUEST_TIME'] ?? null;
        $float = $seen->getServerParams()['REQUEST_TIME_FLOAT'] ?? null;
        self::assertIsInt($time);
        self::assertIsFloat($float);
        self::assertSame((int) $float, $time);
        self::assertGreaterThanOrEqual($before, $time);
    }

    public function test_a_forwarded_scheme_counts_only_from_a_trusted_peer(): void
    {
        $scheme = static function (string $peer, string $trusted): string {
            $seen = 'none';
            self::adapter(TrustedProxies::fromList($trusted === '' ? [] : [$trusted]))->respond(
                new Request(new FakeClient($peer), 'GET', new Uri('http://example.com/'), [
                    'Host' => 'example.com',
                    'X-Forwarded-Proto' => 'https',
                ]),
                static function (ServerRequestInterface $request) use (&$seen): ResponseInterface {
                    $seen = $request->getUri()->getScheme();

                    return new Response(204);
                },
            );

            return $seen;
        };

        self::assertSame('https', $scheme('10.0.0.5', '10.0.0.0/8'));
        self::assertSame('http', $scheme('198.51.100.7', '10.0.0.0/8'));
    }

    public function test_each_request_gets_a_connection_that_reports_its_own_client(): void
    {
        $client = new FakeClient();
        $connection = null;

        self::adapter()->respond(
            new Request($client, 'GET', new Uri('http://example.com/'), ['Host' => 'example.com']),
            static function (ServerRequestInterface $request, ClientConnectionInterface $given) use (&$connection): ResponseInterface {
                $connection = $given;

                return new Response(204);
            },
        );

        self::assertInstanceOf(ClientConnectionInterface::class, $connection);
        self::assertFalse($connection->isGone());
        $client->close();
        self::assertTrue($connection->isGone());
    }

    /**
     * The hot path: a buffered response is produced inside the request
     * Fiber's own start(), so amphp's Fiber for the request returns it
     * without suspending, while the handler ran on a Fiber of its own.
     */
    public function test_a_buffered_response_is_returned_without_suspending_the_request_fiber(): void
    {
        $handlerFiber = null;
        $requestFiber = new Fiber(static function () use (&$handlerFiber): AmphpResponse {
            return self::adapter()->respond(
                self::get(),
                static function () use (&$handlerFiber): ResponseInterface {
                    $handlerFiber = Fiber::getCurrent();

                    return new Response(200, [], 'ok');
                },
            );
        });

        $requestFiber->start();

        self::assertTrue($requestFiber->isTerminated(), 'respond() suspended amphp\'s Fiber for a buffered response');
        self::assertSame('ok', $requestFiber->getReturn()->getBody()->read());
        self::assertInstanceOf(Fiber::class, $handlerFiber);
        self::assertNotSame($requestFiber, $handlerFiber, 'the handler runs on a Fiber of its own');
    }

    public function test_a_request_runs_on_the_fiber_the_previous_request_parked(): void
    {
        $adapter = self::adapter();
        $fibers = [];
        $handler = static function () use (&$fibers): ResponseInterface {
            $fibers[] = Fiber::getCurrent();

            return new Response(204);
        };

        $adapter->respond(self::get(), $handler);
        $adapter->respond(self::get(), $handler);

        self::assertCount(2, $fibers);
        self::assertInstanceOf(Fiber::class, $fibers[0]);
        self::assertSame($fibers[0], $fibers[1], 'a Fiber was created for a request while one was parked');
    }

    /**
     * Requests in flight together each hold a Fiber of their own, and
     * every one of those Fibers serves a later request.
     */
    public function test_requests_in_flight_together_run_on_distinct_fibers(): void
    {
        $adapter = self::adapter();
        $fibers = [];
        $handler = static function () use (&$fibers): ResponseInterface {
            $fibers[] = Fiber::getCurrent();
            self::wait(0.01);

            return new Response(204);
        };

        $first = async(static fn (): AmphpResponse => $adapter->respond(self::get(), $handler));
        $second = async(static fn (): AmphpResponse => $adapter->respond(self::get(), $handler));
        $first->await();
        $second->await();
        $adapter->respond(self::get(), $handler);
        $adapter->respond(self::get(), $handler);

        self::assertCount(4, $fibers);
        self::assertNotSame($fibers[0], $fibers[1]);
        self::assertContains($fibers[2], [$fibers[0], $fibers[1]]);
        self::assertContains($fibers[3], [$fibers[0], $fibers[1]]);
    }

    /**
     * What a request keys by its Fiber, here an open transaction, is
     * gone by the time the next request runs on that Fiber, whether its
     * stream was emitted or failed before its emitter ran.
     *
     * @return iterable<string, array{Closure(): ResponseInterface}>
     */
    public static function streamOutcomes(): iterable
    {
        yield 'emitted' => [static fn (): ResponseInterface => new Response(200)];

        yield 'failed before the emitter' => [static function (): ResponseInterface {
            // amphp refuses this header name, so the head is never sent.
            $unsendable = self::createStub(ResponseInterface::class);
            $unsendable->method('getStatusCode')->willReturn(200);
            $unsendable->method('getReasonPhrase')->willReturn('');
            $unsendable->method('getHeaders')->willReturn([':unsendable' => ['x']]);

            return $unsendable;
        }];
    }

    /**
     * @param Closure(): ResponseInterface $head
     */
    #[DataProvider('streamOutcomes')]
    public function test_a_request_keyed_by_its_fiber_leaves_nothing_to_the_next_request_on_it(Closure $head): void
    {
        $adapter = self::adapter();
        $app = new AppScope();
        $transactions = new FiberTransactions();
        $fibers = [];

        $first = $adapter->respond(self::get(), static function () use ($app, $transactions, $head, &$fibers): ResponseInterface {
            $fibers[] = Fiber::getCurrent();
            $scope = new RequestScope($app);
            $owner = $transactions->open();
            $scope->onDispose(static fn () => $transactions->close($owner));

            return new StreamedResponse(
                $head(),
                static fn (ResponseWriter $writer) => $writer->write('one'),
                new StreamScopeLease($app, $scope, 'GET', '/'),
            );
        });
        self::drain($first);

        $inherited = null;
        $adapter->respond(self::get(), static function () use ($transactions, &$fibers, &$inherited): ResponseInterface {
            $fibers[] = Fiber::getCurrent();

            try {
                $transactions->assertNone();
                $inherited = false;
            } catch (TransactionException) {
                $inherited = true;
            }

            return new Response(204);
        });

        self::assertSame($fibers[0], $fibers[1] ?? null, 'the second request ran on another Fiber');
        self::assertFalse($inherited, 'the second request inherited the first one\'s transaction');
    }

    public function test_a_handler_that_suspends_hands_its_response_over_when_it_has_one(): void
    {
        $response = self::adapter()->respond(self::get(), static function (): ResponseInterface {
            self::wait(0.01);

            return new Response(200, [], 'later');
        });

        self::assertSame('later', $response->getBody()->read());
    }

    /**
     * Dispatch, the emitter and the release of the request scope run on
     * the one Fiber that serves the request.
     */
    public function test_dispatch_the_emitter_and_the_scope_release_run_on_one_fiber(): void
    {
        $app = new AppScope();
        $scope = new RequestScope($app);
        $fibers = [];
        $releases = 0;
        $scope->onDispose(static function () use (&$fibers, &$releases): void {
            $fibers['release'] = Fiber::getCurrent();
            $releases++;
        });

        $response = self::adapter()->respond(self::get(), static function () use (&$fibers, $app, $scope): ResponseInterface {
            $fibers['dispatch'] = Fiber::getCurrent();

            return new StreamedResponse(
                new Response(200, ['Content-Type' => 'text/plain']),
                static function (ResponseWriter $writer) use (&$fibers): void {
                    $fibers['emitter'] = Fiber::getCurrent();
                    $writer->write('one');
                    $writer->write('two');
                },
                new StreamScopeLease($app, $scope, 'GET', '/'),
            );
        });

        self::assertSame(['dispatch'], array_keys($fibers), 'the emitter waits until the head has been handed over');
        self::assertSame('onetwo', self::drain($response));
        self::assertSame(200, $response->getStatus());
        self::assertSame('text/plain', $response->getHeader('content-type'));
        self::assertNull($response->getHeader('content-length'));
        self::assertInstanceOf(Fiber::class, $fibers['dispatch']);
        self::assertSame($fibers['dispatch'], $fibers['emitter']);
        self::assertSame($fibers['dispatch'], $fibers['release'] ?? null);
        self::assertSame(1, $releases);
    }

    /**
     * An entity manager registry created while the request is
     * dispatched serves the emitter, which runs on the same Fiber, and
     * refuses every other Fiber.
     */
    public function test_the_emitter_may_use_what_dispatch_opened_and_no_other_fiber_may(): void
    {
        $registry = null;

        $response = self::adapter()->respond(self::get(), static function () use (&$registry): ResponseInterface {
            $registry = EntityManagerRegistry::create(OrmFactoryRegistry::create([], MetadataRegistry::fromClasses([])));

            return new StreamedResponse(new Response(200), static function (ResponseWriter $writer) use (&$registry): void {
                try {
                    $registry?->manager('none');
                } catch (InvalidArgumentException) {
                    // Past the Fiber check: this Fiber owns the registry,
                    // which merely has no such connection.
                    $writer->write('owner');
                }
            });
        });

        self::assertSame('owner', self::drain($response));
        self::assertInstanceOf(EntityManagerRegistry::class, $registry);

        $this->expectException(CrossFiberAccessException::class);
        (new Fiber(static fn () => $registry->manager('none')))->start();
    }

    /**
     * A client that does not read holds the emitter once the pipe is
     * full: at most STREAM_BUFFER_BYTES of a 10 MiB body are accepted,
     * and every chunk then arrives whole and in order.
     */
    public function test_a_body_nobody_reads_holds_the_emitter_at_the_pipe_bound_and_keeps_its_order(): void
    {
        $chunk = 8_192;
        $chunks = intdiv(10 * 1024 * 1024, $chunk);
        $accepted = 0;

        $emitter = static function (ResponseWriter $writer) use ($chunk, $chunks, &$accepted): void {
            for ($i = 0; $i < $chunks; $i++) {
                $writer->write(str_pad((string) $i, $chunk, '.'));
                $accepted += $chunk;
            }
        };
        $response = self::adapter()->respond(self::get(), static fn (): ResponseInterface => new StreamedResponse(new Response(200), $emitter));

        self::wait(0.1);

        self::assertGreaterThan(0, $accepted, 'the emitter ran');
        self::assertLessThanOrEqual(64 * 1024, $accepted, 'the emitter is held at the 64 KiB pipe bound');
        self::assertSame(AmphpAdapter::STREAM_BUFFER_BYTES, 64 * 1024);

        $body = self::drain($response);

        self::assertSame($chunks * $chunk, strlen($body));

        foreach (str_split($body, $chunk) as $i => $received) {
            if ($received !== str_pad((string) $i, $chunk, '.')) {
                self::fail("chunk {$i} arrived out of order");
            }
        }
    }

    /**
     * A client that leaves fails the write waiting on the full pipe, and
     * every later write, with ClientGoneException. The scope is released
     * once, and the departure is recorded at info, nothing above it.
     */
    public function test_a_client_that_leaves_fails_the_emitters_writes_and_releases_the_scope_once(): void
    {
        $client = new FakeClient();
        $app = new AppScope();
        $scope = new RequestScope($app);
        $releases = 0;
        $scope->onDispose(static function () use (&$releases): void {
            $releases++;
        });
        $failures = [];

        $emitter = static function (ResponseWriter $writer) use (&$failures): void {
            try {
                // Past the pipe's buffer: waits for a reader.
                $writer->write(str_repeat('x', AmphpAdapter::STREAM_BUFFER_BYTES + 1));
            } catch (ClientGoneException $e) {
                $failures[] = $e->getPrevious() === null ? null : $e->getPrevious()::class;
            }

            try {
                $writer->write('after');
            } catch (ClientGoneException $e) {
                $failures[] = $e->getPrevious() === null ? null : $e->getPrevious()::class;

                throw $e;
            }
        };

        $log = self::capturingTheLog(static function () use ($client, $app, $scope, $emitter): void {
            self::adapter()->respond(
                new Request($client, 'GET', new Uri('http://example.com/'), ['Host' => 'example.com']),
                static fn (): ResponseInterface => new StreamedResponse(
                    new Response(200),
                    $emitter,
                    new StreamScopeLease($app, $scope, 'GET', '/'),
                ),
            );

            self::wait(0.05);
            $client->close();
            self::wait(0.05);
        });

        self::assertSame([DisposedException::class, ClosedException::class], $failures);
        self::assertSame(1, $releases);
        self::assertSame(['[info] Client left during a streamed response.'], $log);
    }

    /**
     * A kept-alive connection serving one stream after another holds what
     * the streams in flight on it need, not what every stream it served
     * left behind: one close hook, and no finished stream's pipe.
     */
    public function test_a_connection_holds_one_close_hook_however_many_streams_it_served(): void
    {
        $adapter = self::adapter();
        $client = new FakeClient();

        for ($i = 0; $i < 100; $i++) {
            $response = $adapter->respond(
                new Request($client, 'GET', new Uri('http://example.com/'), ['Host' => 'example.com']),
                static fn (): ResponseInterface => new StreamedResponse(new Response(200), static function (ResponseWriter $writer): void {
                    $writer->write('chunk');
                }),
            );

            self::assertSame('chunk', self::drain($response));
        }

        self::assertSame(1, $client->onCloseRegistrations(), 'a close hook per stream served');
        self::assertSame(0, self::openStreams($adapter, $client), 'a finished stream is still held');

        $connection = \WeakReference::create($client);
        unset($client, $response);
        gc_collect_cycles();

        self::assertNull($connection->get(), 'the adapter keeps a finished connection alive');
    }

    /**
     * Two streams in flight on one connection, both waiting on a full
     * pipe: the client's close fails both writes.
     */
    public function test_a_close_fails_every_stream_in_flight_on_the_connection(): void
    {
        $adapter = self::adapter();
        $client = new FakeClient();
        $failures = [];
        $emitter = static function (ResponseWriter $writer) use (&$failures): void {
            try {
                $writer->write(str_repeat('x', AmphpAdapter::STREAM_BUFFER_BYTES + 1));
            } catch (ClientGoneException $e) {
                $failures[] = $e->getPrevious() === null ? null : $e->getPrevious()::class;
            }
        };

        self::capturingTheLog(static function () use ($adapter, $client, $emitter): void {
            for ($i = 0; $i < 2; $i++) {
                $adapter->respond(
                    new Request($client, 'GET', new Uri('http://example.com/'), ['Host' => 'example.com']),
                    static fn (): ResponseInterface => new StreamedResponse(new Response(200), $emitter),
                );
            }

            self::wait(0.05);
            self::assertSame(2, self::openStreams($adapter, $client), 'both streams are in flight');
            $client->close();
            self::wait(0.05);
        });

        self::assertSame([DisposedException::class, DisposedException::class], $failures);
        self::assertSame(0, self::openStreams($adapter, $client));
    }

    /**
     * amphp sends no body for HEAD, so the emitter is never run: the
     * stream is settled without it and the head says what GET would.
     */
    public function test_a_streamed_head_response_releases_its_scope_without_emitting(): void
    {
        $emitted = false;
        $app = new AppScope();
        $scope = new RequestScope($app);
        $streamed = new StreamedResponse(
            new Response(200, ['X-Kind' => 'stream']),
            static function () use (&$emitted): void {
                $emitted = true;
            },
            new StreamScopeLease($app, $scope, 'GET', '/'),
        );

        $response = self::adapter()->respond(
            new Request(new FakeClient(), 'HEAD', new Uri('http://example.com/'), ['Host' => 'example.com']),
            static fn (): ResponseInterface => $streamed,
        );

        self::assertTrue($scope->isDisposed());
        self::assertFalse($emitted);
        self::assertSame('stream', $response->getHeader('x-kind'));
        self::assertNull($response->getHeader('content-length'));
    }

    /**
     * An emitter that fails after the head was sent closes the
     * connection, so the client sees a truncated body rather than a
     * complete one, and the failure is logged.
     */
    public function test_an_emitter_failure_closes_the_connection_and_is_logged(): void
    {
        $client = new FakeClient();
        $response = null;

        $log = self::capturingTheLog(static function () use ($client, &$response): void {
            $response = self::adapter()->respond(
                new Request($client, 'GET', new Uri('http://example.com/'), ['Host' => 'example.com']),
                static fn (): ResponseInterface => new StreamedResponse(new Response(200), static function (ResponseWriter $writer): void {
                    $writer->write('partial');

                    throw new RuntimeException('emitter broke');
                }),
            );

            self::wait(0.05);
        });

        self::assertInstanceOf(AmphpResponse::class, $response);
        self::assertSame(200, $response->getStatus());
        self::assertTrue($client->isClosed());
        self::assertCount(1, $log);
        self::assertStringStartsWith(
            'Streamed response emitter failed after the status and headers were sent; the connection is closed: RuntimeException: emitter broke in ',
            $log[0],
        );
    }

    public function test_a_handler_failure_is_a_500_that_names_nothing_from_it(): void
    {
        $response = self::adapter()->respond(self::get(), static function (): never {
            throw new RuntimeException('SENSITIVE_INTERNAL_DETAIL');
        });

        self::assertSame(500, $response->getStatus());
        self::assertStringNotContainsString('SENSITIVE', (string) $response->getBody()->read());
    }

    /**
     * amphp admits a Host port past 65535, which no URI can hold: the
     * request is the fixed 400 an unreadable forwarded scheme gets, with
     * a fixed log line, and the handler never runs.
     */
    public function test_a_host_port_no_uri_can_hold_is_a_400_before_the_handler(): void
    {
        $called = false;
        $response = null;

        $log = self::capturingTheLog(static function () use (&$called, &$response): void {
            $response = self::adapter()->respond(
                new Request(new FakeClient(), 'GET', new Uri('http://example.com/'), ['Host' => 'example.com:70000']),
                static function () use (&$called): ResponseInterface {
                    $called = true;

                    return new Response(200);
                },
            );
        });

        self::assertInstanceOf(AmphpResponse::class, $response);
        self::assertSame(400, $response->getStatus());
        self::assertSame(['error' => RuntimeAdapterInterface::MALFORMED_BODY_MESSAGE], json_decode((string) $response->getBody()->read(), true));
        self::assertFalse($called);
        self::assertSame(['Rejected request: unreadable-host'], $log);
    }

    public function test_the_health_path_answers_without_the_handler(): void
    {
        $called = false;
        $response = self::adapter()->respond(
            new Request(new FakeClient(), 'GET', new Uri('http://example.com' . AmphpAdapter::HEALTH_PATH), ['Host' => 'example.com']),
            static function () use (&$called): ResponseInterface {
                $called = true;

                return new Response(200);
            },
        );

        self::assertSame(204, $response->getStatus());
        self::assertFalse($called);
    }

    public function test_the_response_keeps_status_reason_headers_cookies_and_body(): void
    {
        $response = self::adapter()->respond(self::get(), static fn (): ResponseInterface => (new Response(201, ['X-Multi' => ['a', 'b']], 'created', '1.1', 'Made'))
            ->withAddedHeader('Set-Cookie', 'a=1; Path=/; Expires=Wed, 09 Jun 2027 10:18:14 GMT')
            ->withAddedHeader('Set-Cookie', 'b=2'));

        self::assertSame(201, $response->getStatus());
        self::assertSame('Made', $response->getReason());
        self::assertSame(['a', 'b'], $response->getHeaderArray('x-multi'));
        self::assertSame(['a=1; Path=/; Expires=Wed, 09 Jun 2027 10:18:14 GMT', 'b=2'], $response->getHeaderArray('set-cookie'));
        self::assertSame('7', $response->getHeader('content-length'));
        self::assertSame('created', $response->getBody()->read());
        self::assertNull($response->getHeader('connection'));
    }

    public function test_a_response_without_its_own_reason_phrase_gets_the_status_default(): void
    {
        $missing = self::adapter()->respond(self::get(), static fn (): ResponseInterface => new Response(404));
        $unknown = self::adapter()->respond(self::get(), static fn (): ResponseInterface => new Response(299, reason: ''));

        self::assertSame('Not Found', $missing->getReason());
        self::assertSame(299, $unknown->getStatus());
        self::assertSame('', $unknown->getReason());
    }

    /**
     * A HEAD handler may declare the GET length over an empty body; that
     * length is what goes out, and a GET answer is measured from its body.
     */
    public function test_a_head_response_keeps_its_declared_content_length(): void
    {
        $sized = static fn (): ResponseInterface => new Response(200, ['Content-Length' => '11']);

        $head = self::adapter()->respond(new Request(new FakeClient(), 'HEAD', new Uri('http://example.com/'), ['Host' => 'example.com']), $sized);
        $get = self::adapter()->respond(self::get(), $sized);

        self::assertSame('11', $head->getHeader('content-length'));
        self::assertSame('0', $get->getHeader('content-length'));
    }

    public function test_a_response_sent_before_the_body_was_read_closes_the_connection(): void
    {
        $request = new Request(new FakeClient(), 'POST', new Uri('http://example.com/'), [
            'Host' => 'example.com',
            'Content-Length' => '7',
        ], 'payload');

        $unread = self::adapter()->respond($request, static fn (): ResponseInterface => new Response(413));
        $read = self::adapter()->respond(
            new Request(new FakeClient(), 'POST', new Uri('http://example.com/'), ['Host' => 'example.com', 'Content-Length' => '7'], 'payload'),
            static function (ServerRequestInterface $request): ResponseInterface {
                $request->getBody()->getContents();

                return new Response(200);
            },
        );

        self::assertSame('close', $unread->getHeader('connection'));
        self::assertNull($read->getHeader('connection'));
    }

    /**
     * A request with no Transfer-Encoding and no positive Content-Length
     * has no body under HTTP/1.1 framing: the application gets an empty,
     * sized, seekable one, amphp's own is never read, and the connection
     * stays open. Bytes amphp holds for such a request (none, from its
     * driver) would not reach the application.
     *
     * @return iterable<string, array{string, array<string, string>}>
     */
    public static function bodylessRequests(): iterable
    {
        yield 'a GET with no length' => ['GET', ['Host' => 'example.com']];
        yield 'a POST of zero length' => ['POST', ['Host' => 'example.com', 'Content-Length' => '0']];
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('bodylessRequests')]
    public function test_a_request_that_declares_no_body_gets_an_empty_one_and_keeps_the_connection(
        string $method,
        array $headers,
    ): void {
        $seen = null;
        $response = self::adapter()->respond(
            new Request(new FakeClient(), $method, new Uri('http://example.com/'), $headers, 'never read'),
            static function (ServerRequestInterface $request) use (&$seen): ResponseInterface {
                $body = $request->getBody();
                $seen = [$body->getSize(), $body->isSeekable(), (string) $body];

                return new Response(200);
            },
        );

        self::assertSame([0, true, ''], $seen);
        self::assertNull($response->getHeader('connection'));
    }

    /**
     * The streamed body as the driver reads it, from this Fiber.
     */
    private static function drain(AmphpResponse $response): string
    {
        $body = '';

        while (null !== $chunk = $response->getBody()->read()) {
            $body .= $chunk;
        }

        return $body;
    }

    private static function wait(float $seconds): void
    {
        $resume = EventLoop::getSuspension();
        EventLoop::delay($seconds, static fn () => $resume->resume());
        $resume->suspend();
    }

    /**
     * Runs $run with `error_log()` pointed at a file of its own and
     * returns the entries written, PHP's timestamp stripped.
     *
     * @param callable(): void $run
     * @return list<string>
     */
    private static function capturingTheLog(callable $run): array
    {
        $log = tempnam(sys_get_temp_dir(), 'kinetis-amphp-');
        self::assertIsString($log);
        $previous = ini_set('error_log', $log);

        try {
            $run();
            $written = (string) file_get_contents($log);
        } finally {
            ini_set('error_log', $previous === false ? '' : $previous);
            unlink($log);
        }

        return array_map(
            static fn (string $entry): string => (string) preg_replace('/^\[[^\]]*\] /', '', $entry),
            array_values(array_filter(explode(PHP_EOL, $written), static fn (string $entry): bool => $entry !== '')),
        );
    }

    /**
     * The streams $adapter holds open on $client's connection.
     */
    private static function openStreams(AmphpAdapter $adapter, FakeClient $client): int
    {
        /** @var \WeakMap<object, \Countable> $streams */
        $streams = (fn (): \WeakMap => $this->streams)->call($adapter);

        return \count($streams[$client] ?? []);
    }

    private static function get(): Request
    {
        return new Request(new FakeClient(), 'GET', new Uri('http://example.com/'), ['Host' => 'example.com']);
    }

    private static function adapter(?TrustedProxies $proxies = null): AmphpAdapter
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);

        return new AmphpAdapter(
            $proxies ?? TrustedProxies::fromList([]),
            new InheritedServerSocketFactory($socket),
            (string) stream_socket_get_name($socket, false),
            new ServerConfig(),
            static function (): void {},
        );
    }
}
