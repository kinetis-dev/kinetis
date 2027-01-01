<?php

declare(strict_types=1);

namespace Kinetis\Tests\Http;

use Kinetis\Container\AppScope;
use Kinetis\Http\Kernel;
use Kinetis\Http\Middleware\SecurityHeadersMiddleware;
use Kinetis\Http\Routing\Router;
use Kinetis\Http\StreamedResponse;
use Kinetis\Runtime\AppEnvironment;
use Kinetis\Runtime\StreamableResponseInterface;
use Kinetis\Tests\Fixtures\InMemoryLogger;
use Kinetis\Tests\Fixtures\RecordingResponseWriter;
use Kinetis\Tests\Http\Fixtures\StreamDisplacingMiddleware;
use Kinetis\Tests\Http\Fixtures\StreamFailingMiddleware;
use Kinetis\Tests\Http\Fixtures\StreamHeaderMiddleware;
use Kinetis\Tests\Http\Fixtures\StreamingFixtureController;
use Kinetis\Tests\Http\Fixtures\StreamProbe;
use Kinetis\Tests\Http\Fixtures\StreamReplacingMiddleware;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use Revolt\EventLoop;
use RuntimeException;

require_once __DIR__ . '/Fixtures/gc_collect_cycles_spy.php';

/**
 * A successful StreamableResponseInterface keeps its RequestScope alive
 * through body emission, and is released on every path that can reach
 * it: the emitter's own completion, `abandon()` from an owner that will
 * never write the body, and the last wrapper being dropped unsettled,
 * which is what a global middleware displacing it (with a buffered
 * response, with a stream of its own, or by failing) amounts to. A later
 * request never releases an earlier request's stream.
 */
final class KernelStreamScopeTest extends TestCase
{
    private InMemoryLogger $logger;

    #[\Override]
    protected function setUp(): void
    {
        StreamProbe::reset();
        $this->logger = new InMemoryLogger();
    }

    /**
     * A wrapper a test dropped queues its release; run it here, so it
     * lands in this test's probe rather than the next one's.
     */
    #[\Override]
    protected function tearDown(): void
    {
        StreamProbe::$displaced = null;
        \gc_collect_cycles();
        self::turnLoop();
    }

    /**
     * One loop turn, the one an adapter gives the loop after each request.
     */
    private static function turnLoop(): void
    {
        $suspension = EventLoop::getSuspension();
        EventLoop::defer($suspension->resume(...));
        $suspension->suspend();
    }

    /**
     * $outermost stands in for SecurityHeadersMiddleware, the one global
     * position outside ExceptionHandlerMiddleware, the only place a
     * middleware failure reaches `handle()`'s caller rather than becoming
     * that middleware's own 500.
     *
     * @param list<class-string<\Psr\Http\Server\MiddlewareInterface>> $globalMiddleware
     * @param class-string<\Psr\Http\Server\MiddlewareInterface>|null $outermost
     */
    private function kernel(bool $collectsCycles = false, array $globalMiddleware = [], ?string $outermost = null): Kernel
    {
        $app = new AppScope();
        $app->instance(AppEnvironment::class, AppEnvironment::Production);
        $app->instance(LoggerInterface::class, $this->logger);

        if ($outermost !== null) {
            $app->bind(SecurityHeadersMiddleware::class, $outermost);
        }

        foreach ($globalMiddleware as $middleware) {
            $app->middleware($middleware);
        }

        $app->boot();

        $router = new Router();
        $router->register(StreamingFixtureController::class);

        return new Kernel($app, $router, collectsCyclesAfterRequest: $collectsCycles);
    }

    private function stream(Kernel $kernel, string $path = '/stream', string $tag = 'alpha'): ResponseInterface
    {
        return $kernel->handle(new ServerRequest('GET', $path, ['X-Tag' => $tag]));
    }

    private static function emit(ResponseInterface $response, ?RecordingResponseWriter $writer = null): void
    {
        self::assertInstanceOf(StreamableResponseInterface::class, $response);
        ($response->getEmitter())($writer ?? new RecordingResponseWriter());
    }

    private static function abandon(?ResponseInterface $response): void
    {
        self::assertInstanceOf(StreamableResponseInterface::class, $response);
        $response->abandon();
    }

    /**
     * @return list<array{level: string, message: string, context: array<string, mixed>}>
     */
    private function records(string $level): array
    {
        return array_values(array_filter($this->logger->records, static fn (array $r): bool => $r['level'] === $level));
    }

    /**
     * StreamTagMiddleware registers StreamTagInterface on the request's
     * own scope and nothing else does (it is not autowirable), so the
     * emitter resolving it proves it ran against that same scope rather
     * than a fresh or disconnected one. The dispose hook runs after the
     * last byte, not before the first.
     */
    public function test_a_streamed_emitter_resolves_from_the_scope_a_middleware_populated(): void
    {
        $response = $this->stream($this->kernel(), tag: 'alpha');

        self::assertInstanceOf(StreamedResponse::class, $response);
        self::assertSame(['dispatch:alpha'], StreamProbe::$events, 'nothing is emitted or disposed before the emitter runs');

        self::emit($response);

        self::assertSame(['dispatch:alpha', 'emitted:alpha', 'disposed'], StreamProbe::$events);
        self::assertTrue(StreamProbe::$scopes[0]->isDisposed());
    }

    /**
     * The source is consumed inside the scope and ended (its `finally`
     * run) before the one release disposes that scope.
     */
    public function test_an_event_stream_ends_its_source_before_its_scope_is_released_once(): void
    {
        $response = $this->stream($this->kernel(), '/stream/events', 'alpha');

        $writer = new RecordingResponseWriter();
        self::emit($response, $writer);

        $response->abandon();

        self::assertSame("data: alpha\n\ndata: second\n\n", $writer->body());
        self::assertSame(['dispatch:alpha', 'source finally', 'disposed'], StreamProbe::$events);
    }

    /**
     * HEAD releases the scope inside `handle()` and hands back a stream
     * with the same head and nothing to write: whatever an adapter does
     * with it, the route's emitter never runs.
     */
    public function test_a_head_request_abandons_the_stream_without_running_its_emitter(): void
    {
        $response = $this->kernel()->handle(new ServerRequest('HEAD', '/stream', ['X-Tag' => 'alpha']));

        self::assertSame(['dispatch:alpha', 'disposed'], StreamProbe::$events);
        self::assertTrue(StreamProbe::$scopes[0]->isDisposed());
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('Streaming', $response->getReasonPhrase());
        self::assertSame('text/event-stream', $response->getHeaderLine('Content-Type'));
        self::assertFalse($response->hasHeader('Content-Length'));

        $writer = new RecordingResponseWriter();
        self::emit($response, $writer);
        $response->abandon();

        self::assertSame('', $writer->body());
        self::assertSame(['dispatch:alpha', 'disposed'], StreamProbe::$events);
    }

    public function test_the_wrapper_preserves_the_original_status_headers_and_reason(): void
    {
        $response = $this->stream($this->kernel());

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('Streaming', $response->getReasonPhrase());
        self::assertSame('1.1', $response->getProtocolVersion());
        self::assertSame('text/event-stream', $response->getHeaderLine('Content-Type'));
    }

    /**
     * A middleware setting a header on the returned response builds a
     * clone of the wrapper. That clone carries the same emitter closure,
     * so it carries the same lease: the scope is still released, and
     * released once.
     */
    public function test_a_middleware_header_clone_keeps_the_same_lease(): void
    {
        $response = $this->stream($this->kernel(globalMiddleware: [StreamHeaderMiddleware::class]), tag: 'alpha');

        self::assertSame('yes', $response->getHeaderLine('X-Wrapped'));
        self::assertSame('text/event-stream', $response->getHeaderLine('Content-Type'));

        self::emit($response);

        self::assertSame(['dispatch:alpha', 'emitted:alpha', 'disposed'], StreamProbe::$events);
        self::assertTrue(StreamProbe::$scopes[0]->isDisposed());
    }

    /**
     * Part of the body is already on the wire, so the emitter's own
     * failure is the outcome: a disposal failure underneath it is logged
     * and discarded rather than replacing it.
     */
    public function test_an_emitter_failure_stays_primary_when_disposal_also_fails(): void
    {
        $response = $this->stream($this->kernel(), '/stream/failing-emitter');

        try {
            self::emit($response);
            self::fail('the emitter failure must propagate');
        } catch (RuntimeException $e) {
            self::assertSame('the emitter itself failed', $e->getMessage());
        }

        self::assertTrue(StreamProbe::$scopes[0]->isDisposed(), 'the scope is released even when the emitter failed');

        $errors = $this->records('error');
        self::assertCount(1, $errors);
        self::assertSame('dispose callback failed', $errors[0]['context']['message']);
    }

    /**
     * Nothing is left to turn a disposal failure into: status, headers
     * and body have already been written. It is logged and contained.
     */
    public function test_a_disposal_failure_after_emission_is_logged_and_contained(): void
    {
        $response = $this->stream($this->kernel(), '/stream/failing-disposal');

        self::emit($response);

        self::assertSame(['dispatch:alpha', 'emitted:alpha', 'disposed'], StreamProbe::$events);

        $errors = $this->records('error');
        self::assertCount(1, $errors);
        self::assertSame('dispose callback failed', $errors[0]['context']['message']);
    }

    /**
     * The settlement an adapter that cannot stream performs: the scope
     * is released and the body is never written.
     */
    public function test_abandoning_a_returned_stream_releases_its_scope_without_emitting(): void
    {
        $response = $this->stream($this->kernel(collectsCycles: true), tag: 'alpha');

        self::abandon($response);

        self::assertSame(['dispatch:alpha', 'disposed'], StreamProbe::$events);
        self::assertTrue(StreamProbe::$scopes[0]->isDisposed());
        self::assertSame(1, StreamProbe::collections(), 'a collection cycle follows the release');
    }

    /**
     * Abandonment settles the stream, so dropping it afterwards releases
     * nothing again and warns about nothing.
     */
    public function test_an_abandoned_stream_is_not_released_again_when_dropped(): void
    {
        $kernel = $this->kernel(collectsCycles: true);

        $response = $this->stream($kernel, tag: 'one');
        self::abandon($response);
        unset($response);
        self::turnLoop();

        self::assertSame(['dispatch:one', 'disposed'], StreamProbe::$events);
        self::assertSame(1, StreamProbe::collections());
        self::assertSame([], $this->records('warning'), 'an abandoned stream is a settled one');
    }

    /**
     * A `with*` clone rebuilds the wrapper around both of its closures,
     * so a middleware that only touched a header hands on a response an
     * adapter can still abandon.
     */
    public function test_a_middleware_header_clone_can_still_be_abandoned(): void
    {
        $response = $this->stream($this->kernel(globalMiddleware: [StreamHeaderMiddleware::class]), tag: 'alpha');

        self::assertSame('yes', $response->getHeaderLine('X-Wrapped'));

        self::abandon($response);

        self::assertSame(['dispatch:alpha', 'disposed'], StreamProbe::$events);
        self::assertTrue(StreamProbe::$scopes[0]->isDisposed());
    }

    /**
     * The two settlements are alternatives, not a sequence: whichever
     * one arrives first disposes, and the other finds nothing to do.
     */
    public function test_a_stream_is_disposed_once_however_many_settlements_reach_it(): void
    {
        $response = $this->stream($this->kernel(), tag: 'one');

        self::emit($response);
        self::abandon($response);
        self::abandon($response);

        self::assertSame(['dispatch:one', 'emitted:one', 'disposed'], StreamProbe::$events);
    }

    /**
     * Global middleware can answer with a buffered response of its own
     * instead of the wrapper dispatch produced. Nothing downstream will
     * ever emit that wrapper, and dropping it releases its scope on the
     * next loop turn, with the warning an unsettled stream gets.
     */
    public function test_a_middleware_replacing_the_stream_releases_its_scope_on_the_next_loop_turn(): void
    {
        $kernel = $this->kernel(collectsCycles: true, globalMiddleware: [StreamReplacingMiddleware::class]);

        $response = $kernel->handle(new ServerRequest('GET', '/stream', [
            'X-Tag' => 'one',
            StreamReplacingMiddleware::HEADER => 'yes',
        ]));

        self::assertSame(202, $response->getStatusCode());
        self::assertNotInstanceOf(StreamableResponseInterface::class, $response);
        self::assertSame(['dispatch:one', 'replaced'], StreamProbe::$events, 'the release is not inline');

        self::turnLoop();

        self::assertSame(['dispatch:one', 'replaced', 'disposed'], StreamProbe::$events);
        self::assertTrue(StreamProbe::$scopes[0]->isDisposed());
        self::assertCount(1, $this->records('warning'));
        self::assertSame(1, StreamProbe::collections());
    }

    /**
     * Global middleware can answer with a stream of its own. The final
     * response streams, but it is not the wrapper this request produced:
     * the replacement stays emittable, and the wrapper it displaced is
     * released once, by whichever settlement reaches it.
     */
    public function test_a_middleware_replacing_the_stream_with_another_stream_releases_only_the_displaced_scope(): void
    {
        $kernel = $this->kernel(collectsCycles: true, globalMiddleware: [StreamDisplacingMiddleware::class]);

        $response = $kernel->handle(new ServerRequest('GET', '/stream', [
            'X-Tag' => 'one',
            StreamDisplacingMiddleware::HEADER => 'yes',
        ]));

        self::assertInstanceOf(StreamableResponseInterface::class, $response);
        self::assertSame(203, $response->getStatusCode());

        self::emit($response);

        self::assertSame(
            ['dispatch:one', 'displaced', 'replacement-emitted'],
            StreamProbe::$events,
            'the replacement is the response an adapter emits, and emitting it releases nothing',
        );
        self::assertFalse(StreamProbe::$scopes[0]->isDisposed());

        self::abandon(StreamProbe::$displaced);
        StreamProbe::$displaced = null;
        self::turnLoop();

        self::assertSame(['dispatch:one', 'displaced', 'replacement-emitted', 'disposed'], StreamProbe::$events);
        self::assertSame(1, StreamProbe::collections());
        self::assertSame([], $this->records('warning'), 'an abandoned stream is a settled one');
    }

    /**
     * A middleware that takes delivery of the stream and then fails
     * leaves handle() exceptionally, so nothing downstream will ever
     * settle the wrapper. Its scope is released once the last reference
     * goes, on the next loop turn.
     */
    public function test_a_middleware_failing_after_the_stream_releases_its_scope_once_dropped(): void
    {
        $kernel = $this->kernel(collectsCycles: true, outermost: StreamFailingMiddleware::class);

        try {
            $kernel->handle(new ServerRequest('GET', '/stream', [
                'X-Tag' => 'one',
                StreamFailingMiddleware::HEADER => 'yes',
            ]));
            self::fail('the middleware failure must propagate');
        } catch (RuntimeException $e) {
            self::assertSame(StreamFailingMiddleware::MESSAGE, $e->getMessage());
        }

        StreamProbe::$displaced = null;
        self::turnLoop();

        self::assertSame(['dispatch:one', 'disposed'], StreamProbe::$events);
        self::assertTrue(StreamProbe::$scopes[0]->isDisposed());
        self::assertSame(1, StreamProbe::collections());
        self::assertCount(1, $this->records('warning'));
    }

    /**
     * Abandoning one request's stream settles only its own scope, never
     * the scope of a stream another request is still holding.
     */
    public function test_abandoning_one_stream_leaves_another_pending(): void
    {
        $kernel = $this->kernel(collectsCycles: true);

        $first = $this->stream($kernel, tag: 'one');
        $second = $this->stream($kernel, tag: 'two');

        self::abandon($first);
        self::turnLoop();

        self::assertSame(['dispatch:one', 'dispatch:two', 'disposed'], StreamProbe::$events);
        self::assertTrue(StreamProbe::$scopes[0]->isDisposed());
        self::assertFalse(StreamProbe::$scopes[1]->isDisposed(), 'the other request keeps its own scope');

        self::emit($second);

        self::assertTrue(StreamProbe::$scopes[1]->isDisposed());
        self::assertSame([], $this->records('warning'));
    }

    /**
     * The defensive path, for a wrapper an owner settled neither way: a
     * caller that reads its status and drops it, an adapter that refuses
     * a stream without abandoning it. Disposal can suspend, so the
     * destructor queues it for the next loop turn instead of running it
     * inline, and the warning names the request.
     */
    public function test_a_dropped_unsettled_stream_releases_its_scope_on_the_next_loop_turn(): void
    {
        $response = $this->stream($this->kernel(collectsCycles: true), tag: 'one');

        unset($response);

        self::assertSame(['dispatch:one'], StreamProbe::$events, 'dropping the wrapper does not dispose inline');
        self::assertFalse(StreamProbe::$scopes[0]->isDisposed());
        self::assertSame([], $this->records('warning'));

        self::turnLoop();

        self::assertSame(['dispatch:one', 'disposed'], StreamProbe::$events);
        self::assertTrue(StreamProbe::$scopes[0]->isDisposed());
        self::assertSame(1, StreamProbe::collections());

        $warnings = $this->records('warning');
        self::assertCount(1, $warnings);
        self::assertSame('GET', $warnings[0]['context']['method']);
        self::assertSame('/stream', $warnings[0]['context']['path']);
    }

    /**
     * Requests overlap on a concurrent runtime: B's `handle()` can run
     * while A's stream is still waiting to be emitted. A's scope belongs
     * to A until A emits it, and B neither releases it nor warns about it.
     */
    public function test_a_later_request_does_not_release_a_stream_still_waiting_to_be_emitted(): void
    {
        $kernel = $this->kernel(collectsCycles: true);

        $first = $this->stream($kernel, tag: 'one');
        $second = $this->stream($kernel, tag: 'two');

        self::assertSame(['dispatch:one', 'dispatch:two'], StreamProbe::$events);
        self::assertFalse(StreamProbe::$scopes[0]->isDisposed(), 'A keeps its scope while B is handled');

        self::emit($first);
        self::emit($second);

        self::assertSame(
            ['dispatch:one', 'dispatch:two', 'emitted:one', 'disposed', 'emitted:two', 'disposed'],
            StreamProbe::$events,
            'each emitter runs against its own live scope and releases it once',
        );
        self::assertSame([], $this->records('warning'));
    }

    /**
     * Two streamed requests through one persistent Kernel each emit
     * against their own scope, so a value one request registered can
     * never be what the next request's emitter resolves.
     */
    public function test_two_persistent_requests_do_not_share_deferred_request_scoped_state(): void
    {
        $kernel = $this->kernel(collectsCycles: true);

        $first = $this->stream($kernel, tag: 'one');
        self::emit($first);

        $second = $this->stream($kernel, tag: 'two');
        self::emit($second);

        self::assertSame(
            ['dispatch:one', 'emitted:one', 'disposed', 'dispatch:two', 'emitted:two', 'disposed'],
            StreamProbe::$events,
        );
        self::assertNotSame(StreamProbe::$scopes[0], StreamProbe::$scopes[1]);
        self::assertTrue(StreamProbe::$scopes[0]->isDisposed());
        self::assertTrue(StreamProbe::$scopes[1]->isDisposed());
        self::assertSame([], $this->records('warning'), 'an emitted stream is not an abandoned one');
    }

    /**
     * The deferred counterpart of the collection cycle an ordinary
     * disposal already forces: it runs once the scope is released, not
     * when the response is returned.
     */
    public function test_a_collection_cycle_follows_a_deferred_release_when_cycle_collection_is_on(): void
    {
        $response = $this->stream($this->kernel(collectsCycles: true));

        self::assertSame(0, StreamProbe::collections(), 'nothing is released yet, so nothing is collected yet');

        self::emit($response);

        self::assertSame(0, StreamProbe::$collectionsAtDisposal, 'collection follows disposal');
        self::assertSame(1, StreamProbe::collections());
    }

    public function test_no_collection_cycle_follows_a_deferred_release_when_cycle_collection_is_off(): void
    {
        $response = $this->stream($this->kernel());

        self::emit($response);

        self::assertTrue(StreamProbe::$scopes[0]->isDisposed());
        self::assertSame(0, StreamProbe::collections());
    }
}
