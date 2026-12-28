<?php

declare(strict_types=1);

namespace Kinetis\Tests\Http\Middleware;

use InvalidArgumentException;
use Kinetis\Config\Config;
use Kinetis\Container\AppScope;
use Kinetis\Container\RequestScope;
use Kinetis\Http\CallableRequestHandler;
use Kinetis\Http\CurrentUserInterface;
use Kinetis\Http\Kernel;
use Kinetis\Http\Middleware\Exception\IdempotencyUnavailableException;
use Kinetis\Http\Middleware\IdempotencyMiddleware;
use Kinetis\Http\Routing\Router;
use Kinetis\Http\StreamedResponse;
use Kinetis\Runtime\ResponseWriter;
use Kinetis\SimpleCache\NullSimpleCache;
use Kinetis\Tests\Fixtures\ConfigurableHttpStatusException;
use Kinetis\Tests\Fixtures\InMemoryLogger;
use Kinetis\Tests\Fixtures\InMemorySimpleCache;
use Kinetis\Tests\Fixtures\NonAtomicCache;
use Kinetis\Tests\Http\Fixtures\FakeCurrentUser;
use Kinetis\Tests\Http\Fixtures\IdempotentFixtureController;
use Kinetis\Tests\Http\Fixtures\SuspendingAtomicCache;
use LogicException;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use Nyholm\Psr7\Stream;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LogLevel;
use Psr\SimpleCache\CacheInterface;
use Revolt\EventLoop;
use Revolt\EventLoop\Suspension;
use RuntimeException;

use function Kinetis\Async\concurrently;

final class IdempotencyMiddlewareTest extends TestCase
{
    private int $calls = 0;

    private function scope(string $userId = 'user-1'): RequestScope
    {
        $app = new AppScope();
        $app->boot();
        $scope = $app->createRequestScope();
        $scope->instance(CurrentUserInterface::class, new FakeCurrentUser($userId));

        return $scope;
    }

    /**
     * @param array<string, string> $config
     */
    private function middleware(
        ?CacheInterface $cache = null,
        ?RequestScope $scope = null,
        array $config = [],
        ?InMemoryLogger $logger = null,
    ): IdempotencyMiddleware {
        return new IdempotencyMiddleware(
            $cache ?? new InMemorySimpleCache(),
            $scope ?? $this->scope(),
            new Config($config),
            $logger ?? new InMemoryLogger(),
        );
    }

    /**
     * @param string|list<string>|null $key the raw field line(s)
     */
    private function request(
        string|array|null $key = '"key-1"',
        string $method = 'POST',
        string $target = '/orders?tenant=7',
        string $body = '{"amount":100}',
    ): ServerRequest {
        $headers = ['Content-Type' => 'application/json'];

        if ($key !== null) {
            $headers[IdempotencyMiddleware::HEADER] = $key;
        }

        return new ServerRequest($method, $target, $headers, Stream::create($body));
    }

    /**
     * Counts its runs and answers what $respond returns.
     *
     * @param ?callable(ServerRequestInterface): ResponseInterface $respond
     */
    private function handler(?callable $respond = null): CallableRequestHandler
    {
        return new CallableRequestHandler(function (ServerRequestInterface $request) use ($respond): ResponseInterface {
            $this->calls++;

            return $respond !== null
                ? $respond($request)
                : new Response(201, ['Content-Type' => 'application/json', 'Location' => '/orders/1'], '{"id":1}');
        });
    }

    /**
     * @return array<string, mixed>
     */
    private static function problem(ResponseInterface $response): array
    {
        self::assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
        $document = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($document);
        self::assertSame($response->getStatusCode(), $document['status']);

        /** @var array<string, mixed> $document */
        return $document;
    }

    /**
     * The second request arrives while the first is suspended inside its
     * handler. With a has()-then-set() claim against a cache that suspends
     * on every round trip, both requests find the key absent and both run
     * the handler; add() lets exactly one claim it.
     */
    public function test_a_concurrent_retry_gets_409_while_the_first_request_runs_once(): void
    {
        $cache = new SuspendingAtomicCache();
        $middleware = $this->middleware($cache);
        /** @var ?Suspension<null> $gate */
        $gate = null;

        $handler = $this->handler(static function () use (&$gate): ResponseInterface {
            if ($gate === null) {
                $gate = EventLoop::getSuspension();
                $gate->suspend();
            }

            return new Response(201, [], 'created');
        });

        [$first, $second] = concurrently([
            fn (): ResponseInterface => $middleware->process($this->request(), $handler),
            function () use ($middleware, $handler, &$gate): ResponseInterface {
                $response = $middleware->process($this->request(), $handler);
                $gate?->resume();

                return $response;
            },
        ]);

        self::assertSame(1, $this->calls, 'the handler ran for both requests');
        self::assertSame(201, $first->getStatusCode());
        self::assertSame(409, $second->getStatusCode());
        self::assertSame('1', $second->getHeaderLine('Retry-After'));
        self::assertSame('about:blank', self::problem($second)['type']);
    }

    public function test_a_retry_while_pending_with_a_different_request_gets_422(): void
    {
        $middleware = $this->middleware();
        $inner = null;

        $middleware->process($this->request(), $this->handler(function () use ($middleware, &$inner): ResponseInterface {
            $inner = $middleware->process($this->request(body: '{"amount":999}'), $this->handler());

            return new Response(201);
        }));

        self::assertInstanceOf(ResponseInterface::class, $inner);
        self::assertSame(422, $inner->getStatusCode());
        self::assertSame(IdempotencyMiddleware::KEY_REUSED_TYPE, self::problem($inner)['type']);
        self::assertSame(1, $this->calls);
    }

    public function test_a_completed_key_replays_the_stored_response_byte_for_byte(): void
    {
        $cache = new InMemorySimpleCache();
        $middleware = $this->middleware($cache);
        $handler = $this->handler(static fn (): ResponseInterface => new Response(
            201,
            ['Content-Type' => 'application/json', 'Location' => '/orders/1', 'Set-Cookie' => 'session=abc', 'X-Multi' => ['a', 'b']],
            '{"id":1}',
            '1.1',
            'Made It',
        ));

        $original = $middleware->process($this->request(), $handler);
        $replay = $middleware->process($this->request(), $handler);

        self::assertSame(1, $this->calls);
        self::assertSame('session=abc', $original->getHeaderLine('Set-Cookie'), 'the original response lost a header');
        self::assertFalse($original->hasHeader(IdempotencyMiddleware::REPLAYED_HEADER));
        self::assertSame('{"id":1}', (string) $original->getBody());

        self::assertSame(201, $replay->getStatusCode());
        self::assertSame('Made It', $replay->getReasonPhrase());
        self::assertSame('{"id":1}', (string) $replay->getBody());
        self::assertSame('true', $replay->getHeaderLine(IdempotencyMiddleware::REPLAYED_HEADER));
        self::assertFalse($replay->hasHeader('Set-Cookie'), 'Set-Cookie was replayed');
        self::assertSame(
            ['Content-Type' => ['application/json'], 'Location' => ['/orders/1'], 'X-Multi' => ['a', 'b']],
            array_diff_key($replay->getHeaders(), [IdempotencyMiddleware::REPLAYED_HEADER => true]),
        );

        $key = $cache->keys()[0];
        self::assertStringStartsWith('idem.', $key);
        self::assertEqualsWithDelta(time() + 86400, $cache->expiresAt($key), 1);
    }

    public function test_the_handler_reads_the_body_from_the_start(): void
    {
        $seen = null;

        $this->middleware()->process($this->request(), $this->handler(static function (ServerRequestInterface $request) use (&$seen): ResponseInterface {
            $seen = $request->getBody()->getContents();

            return new Response(201);
        }));

        self::assertSame('{"amount":100}', $seen);
    }

    /**
     * @return iterable<string, array{ServerRequest}>
     */
    public static function differentRequests(): iterable
    {
        $make = static fn (string $method = 'POST', string $target = '/orders?tenant=7', string $body = '{"amount":100}', string $type = 'application/json'): ServerRequest
            => new ServerRequest($method, $target, ['Content-Type' => $type, IdempotencyMiddleware::HEADER => '"key-1"'], Stream::create($body));

        yield 'body' => [$make(body: '{"amount":101}')];
        yield 'path' => [$make(target: '/refunds?tenant=7')];
        yield 'query' => [$make(target: '/orders?tenant=8')];
        yield 'method' => [$make(method: 'PATCH')];
        yield 'content type' => [$make(type: 'application/x-www-form-urlencoded')];
    }

    #[DataProvider('differentRequests')]
    public function test_a_completed_key_reused_with_a_different_request_gets_422(ServerRequest $different): void
    {
        $middleware = $this->middleware();
        $middleware->process($this->request(), $this->handler());

        $response = $middleware->process($different, $this->handler());

        self::assertSame(1, $this->calls);
        self::assertSame(422, $response->getStatusCode());
        self::assertSame(IdempotencyMiddleware::KEY_REUSED_TYPE, self::problem($response)['type']);
    }

    /**
     * @return iterable<string, array{callable(): ResponseInterface}>
     */
    public static function releasingOutcomes(): iterable
    {
        yield 'returned 500' => [static fn (): ResponseInterface => new Response(500)];
        yield 'returned 503' => [static fn (): ResponseInterface => new Response(503)];
        yield 'thrown exception' => [static fn (): never => throw new RuntimeException('boom')];
        yield 'thrown declared 4xx' => [static fn (): never => throw new ConfigurableHttpStatusException('conflict', 409)];
    }

    /**
     * @param callable(): ResponseInterface $outcome
     */
    #[DataProvider('releasingOutcomes')]
    public function test_a_failed_outcome_releases_the_key_so_a_retry_runs_again(callable $outcome): void
    {
        $cache = new InMemorySimpleCache();
        $middleware = $this->middleware($cache);

        for ($attempt = 1; $attempt <= 2; $attempt++) {
            try {
                $response = $middleware->process($this->request(), $this->handler($outcome));
                self::assertGreaterThanOrEqual(500, $response->getStatusCode());
            } catch (RuntimeException) {
                // Rethrown unchanged, for ExceptionHandlerMiddleware.
            }

            self::assertSame([], $cache->keys(), 'the claim survived the failed outcome');
        }

        self::assertSame(2, $this->calls);
    }

    public function test_a_returned_4xx_is_stored_and_replayed(): void
    {
        $middleware = $this->middleware();
        $handler = $this->handler(static fn (): ResponseInterface => new Response(409, [], 'out of stock'));

        $middleware->process($this->request(), $handler);
        $replay = $middleware->process($this->request(), $handler);

        self::assertSame(1, $this->calls);
        self::assertSame(409, $replay->getStatusCode());
        self::assertSame('out of stock', (string) $replay->getBody());
    }

    public function test_a_streamed_response_is_returned_unchanged_and_a_retry_gets_the_unreplayable_422(): void
    {
        $middleware = $this->middleware();
        $streamed = new StreamedResponse(new Response(200), static function (ResponseWriter $writer): void {});

        $original = $middleware->process($this->request(), $this->handler(static fn (): ResponseInterface => $streamed));
        $retry = $middleware->process($this->request(), $this->handler());

        self::assertSame($streamed, $original);
        self::assertSame(1, $this->calls);
        self::assertSame(422, $retry->getStatusCode());
        self::assertSame(IdempotencyMiddleware::NOT_REPLAYABLE_TYPE, self::problem($retry)['type']);
    }

    public function test_a_body_over_the_ceiling_is_returned_unchanged_and_a_retry_gets_the_unreplayable_422(): void
    {
        $middleware = $this->middleware(config: ['IDEMPOTENCY_MAX_RESPONSE_BYTES' => '4']);
        $oversized = new Response(201, [], '12345');

        $original = $middleware->process($this->request(), $this->handler(static fn (): ResponseInterface => $oversized));
        $retry = $middleware->process($this->request(), $this->handler());

        self::assertSame($oversized, $original);
        self::assertSame('12345', (string) $original->getBody());
        self::assertSame(422, $retry->getStatusCode());
        self::assertSame(IdempotencyMiddleware::NOT_REPLAYABLE_TYPE, self::problem($retry)['type']);
    }

    public function test_a_body_of_exactly_the_ceiling_is_replayed(): void
    {
        $middleware = $this->middleware(config: ['IDEMPOTENCY_MAX_RESPONSE_BYTES' => '4']);
        $handler = $this->handler(static fn (): ResponseInterface => new Response(201, [], '1234'));

        $middleware->process($this->request(), $handler);
        $replay = $middleware->process($this->request(), $handler);

        self::assertSame('1234', (string) $replay->getBody());
        self::assertSame('true', $replay->getHeaderLine(IdempotencyMiddleware::REPLAYED_HEADER));
    }

    public function test_a_cache_failure_while_claiming_answers_503_without_running_the_handler(): void
    {
        $cache = new SuspendingAtomicCache();
        $cache->failing = ['add'];
        $logger = new InMemoryLogger();

        $response = $this->middleware($cache, logger: $logger)->process($this->request(), $this->handler());

        self::assertSame(0, $this->calls);
        self::assertSame(503, $response->getStatusCode());
        self::problem($response);
        self::assertSame(LogLevel::ERROR, $logger->records[0]['level'] ?? null);
    }

    public function test_a_cache_failure_while_storing_still_returns_the_real_response_and_logs_a_warning(): void
    {
        $cache = new SuspendingAtomicCache();
        $cache->failing = ['set'];
        $logger = new InMemoryLogger();

        $response = $this->middleware($cache, logger: $logger)->process($this->request(), $this->handler());

        self::assertSame(1, $this->calls);
        self::assertSame(201, $response->getStatusCode());
        self::assertSame('{"id":1}', (string) $response->getBody());
        self::assertCount(1, $logger->records);
        self::assertSame(LogLevel::WARNING, $logger->records[0]['level']);
        self::assertSame(['add', 'set'], $cache->calls);
    }

    public function test_the_pending_claim_expires_after_the_lock_ttl(): void
    {
        $cache = new InMemorySimpleCache();
        $expiresAt = null;

        $this->middleware($cache, config: ['IDEMPOTENCY_LOCK_SECONDS' => '30'])
            ->process($this->request(), $this->handler(static function () use ($cache, &$expiresAt): ResponseInterface {
                $expiresAt = $cache->expiresAt($cache->keys()[0]);

                return new Response(201);
            }));

        self::assertEqualsWithDelta(time() + 30, $expiresAt, 1);
    }

    public function test_two_principals_with_the_same_key_both_run(): void
    {
        $cache = new InMemorySimpleCache();

        $first = $this->middleware($cache, $this->scope('user-a'))->process($this->request(), $this->handler());
        $second = $this->middleware($cache, $this->scope('user-b'))->process($this->request(), $this->handler());

        self::assertSame(2, $this->calls);
        self::assertFalse($second->hasHeader(IdempotencyMiddleware::REPLAYED_HEADER));
        self::assertSame(201, $first->getStatusCode());
        self::assertCount(2, $cache->keys());
    }

    public function test_a_request_without_a_current_user_is_a_wiring_error(): void
    {
        $app = new AppScope();
        $app->boot();

        $this->expectException(LogicException::class);

        $this->middleware(scope: $app->createRequestScope())->process($this->request(), $this->handler());
    }

    public function test_a_request_without_a_key_or_a_current_user_runs_the_handler(): void
    {
        $app = new AppScope();
        $app->boot();

        $response = $this->middleware(scope: $app->createRequestScope())->process($this->request(key: null), $this->handler());

        self::assertSame(201, $response->getStatusCode());
    }

    public function test_null_simple_cache_is_refused(): void
    {
        $this->expectException(IdempotencyUnavailableException::class);

        $this->middleware(new NullSimpleCache());
    }

    public function test_a_cache_without_atomic_add_is_refused(): void
    {
        $this->expectException(IdempotencyUnavailableException::class);

        $this->middleware(new NonAtomicCache());
    }

    public function test_a_non_positive_setting_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->middleware(config: ['IDEMPOTENCY_LOCK_SECONDS' => '0']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function passThroughMethods(): iterable
    {
        foreach (['GET', 'HEAD', 'PUT', 'DELETE', 'OPTIONS'] as $method) {
            yield $method => [$method];
        }
    }

    #[DataProvider('passThroughMethods')]
    public function test_other_methods_pass_through_untouched(string $method): void
    {
        $cache = new InMemorySimpleCache();
        $middleware = $this->middleware($cache);

        $middleware->process($this->request(method: $method), $this->handler());
        $middleware->process($this->request(method: $method), $this->handler());

        self::assertSame(2, $this->calls);
        self::assertSame([], $cache->keys());
    }

    public function test_a_missing_key_passes_through_unless_required(): void
    {
        $cache = new InMemorySimpleCache();
        $response = $this->middleware($cache)->process($this->request(null), $this->handler());

        self::assertSame(201, $response->getStatusCode());
        self::assertSame([], $cache->keys());

        $required = new class ($cache, $this->scope(), new Config([]), new InMemoryLogger()) extends IdempotencyMiddleware {
            #[\Override]
            protected function required(): bool
            {
                return true;
            }
        };

        $refused = $required->process($this->request(null), $this->handler());

        self::assertSame(1, $this->calls);
        self::assertSame(400, $refused->getStatusCode());
        self::problem($refused);
    }

    /**
     * @return iterable<string, array{string|list<string>}>
     */
    public static function malformedKeys(): iterable
    {
        yield 'token, not a string' => ['key-1'];
        yield 'empty string' => ['""'];
        yield 'unterminated' => ['"key-1'];
        yield 'list of two' => ['"a", "b"'];
        yield 'two field lines' => [['"a"', '"a"']];
        yield 'parameters' => ['"a";p=1'];
        yield 'bad escape' => ['"a\\b"'];
        yield 'non-ascii' => ["\"caf\u{e9}\""];
        yield 'too long' => ['"' . str_repeat('k', 256) . '"'];
    }

    /**
     * @param string|list<string> $key
     */
    #[DataProvider('malformedKeys')]
    public function test_a_malformed_key_gets_400(string|array $key): void
    {
        $response = $this->middleware()->process($this->request($key), $this->handler());

        self::assertSame(0, $this->calls);
        self::assertSame(400, $response->getStatusCode());
        self::problem($response);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function equivalentKeys(): iterable
    {
        yield 'surrounding spaces' => ['"key-1"', ' "key-1" '];
        yield 'escapes' => ['"a\\"b\\\\c"', '"a\\"b\\\\c"'];
        yield 'longest' => ['"' . str_repeat('k', 255) . '"', '"' . str_repeat('k', 255) . '"'];
    }

    #[DataProvider('equivalentKeys')]
    public function test_a_well_formed_key_is_accepted_and_replayed(string $first, string $retry): void
    {
        $middleware = $this->middleware();

        $middleware->process($this->request($first), $this->handler());
        $replay = $middleware->process($this->request($retry), $this->handler());

        self::assertSame(1, $this->calls);
        self::assertSame('true', $replay->getHeaderLine(IdempotencyMiddleware::REPLAYED_HEADER));
    }

    /**
     * Through a real Kernel: the subclass is autowired from the route's
     * RequestScope after the auth middleware, and a declared 4xx thrown by
     * the controller is still raw when it passes this middleware, so the
     * retry runs the controller again.
     */
    public function test_through_a_real_kernel(): void
    {
        $app = new AppScope();
        $app->instance(CacheInterface::class, new InMemorySimpleCache());
        $app->boot();
        $router = new Router();
        $router->register(IdempotentFixtureController::class);
        $kernel = new Kernel($app, $router);
        $post = static fn (string $path, string $key): ServerRequest => new ServerRequest('POST', $path, [IdempotencyMiddleware::HEADER => $key]);

        $first = $kernel->handle($post('/idempotent/orders', '"order"'));
        $replay = $kernel->handle($post('/idempotent/orders', '"order"'));
        $missing = $kernel->handle(new ServerRequest('POST', '/idempotent/orders'));
        $rejected = $kernel->handle($post('/idempotent/rejected', '"rejected"'));
        $rejectedAgain = $kernel->handle($post('/idempotent/rejected', '"rejected"'));

        self::assertSame(200, $first->getStatusCode());
        self::assertSame((string) $first->getBody(), (string) $replay->getBody());
        self::assertSame('true', $replay->getHeaderLine(IdempotencyMiddleware::REPLAYED_HEADER));
        self::assertSame(400, $missing->getStatusCode());
        self::assertSame(400, $rejected->getStatusCode());
        self::assertSame(400, $rejectedAgain->getStatusCode());
        self::assertNotSame((string) $rejected->getBody(), (string) $rejectedAgain->getBody(), 'the thrown 4xx was replayed');
    }
}
