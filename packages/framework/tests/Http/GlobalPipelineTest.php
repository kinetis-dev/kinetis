<?php

declare(strict_types=1);

namespace Kinetis\Tests\Http;

use Fiber;
use Kinetis\Http\GlobalPipeline;
use Kinetis\Instrumentation\Telemetry;
use Kinetis\Runtime\ClientConnectionInterface;
use Kinetis\Runtime\UnobservableClientConnection;
use Kinetis\Tests\Http\Fixtures\ClassLevelMiddleware;
use Kinetis\Tests\Http\Fixtures\GoneClientConnection;
use Kinetis\Tests\Http\Fixtures\RecordingMiddleware;
use Kinetis\Tests\Instrumentation\RecordingTelemetry;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;

final class GlobalPipelineTest extends TestCase
{
    /** @var list<ClientConnectionInterface> */
    private array $reached = [];

    #[\Override]
    protected function setUp(): void
    {
        RecordingMiddleware::$log = [];
    }

    /**
     * @param list<MiddlewareInterface> $middleware
     */
    private function pipeline(array $middleware, ClientConnectionInterface $connection, ?Telemetry $telemetry = null): GlobalPipeline
    {
        return new GlobalPipeline(
            $middleware,
            function (ServerRequestInterface $request, ClientConnectionInterface $connection): ResponseInterface {
                $this->reached[] = $connection;

                return new Response(200);
            },
            $connection,
            $telemetry ?? new Telemetry(),
        );
    }

    public function test_middleware_runs_in_list_order_and_the_core_receives_the_pipelines_connection(): void
    {
        $connection = new GoneClientConnection();

        $response = $this->pipeline([new ClassLevelMiddleware()], $connection)->handle(new ServerRequest('GET', '/'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([ClassLevelMiddleware::class], RecordingMiddleware::$log);
        self::assertSame([$connection], $this->reached);
    }

    /**
     * The handler a middleware receives may be called twice, and from a
     * Fiber of its own while another pipeline with another connection
     * runs in between; every call reaches the core with its own
     * pipeline's connection.
     */
    public function test_an_inner_handler_called_again_from_another_fiber_keeps_its_own_connection(): void
    {
        $forking = new class () implements MiddlewareInterface {
            public ?Fiber $fiber = null;

            #[\Override]
            public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
            {
                $this->fiber ??= new Fiber(static function () use ($handler, $request): ResponseInterface {
                    Fiber::suspend();

                    return $handler->handle($request);
                });

                if (!$this->fiber->isStarted()) {
                    $this->fiber->start();
                }

                return $handler->handle($request);
            }
        };
        $gone = new GoneClientConnection();
        $connected = new UnobservableClientConnection();

        $this->pipeline([$forking], $gone)->handle(new ServerRequest('GET', '/'));
        $this->pipeline([$forking], $connected)->handle(new ServerRequest('GET', '/'));
        self::assertNotNull($forking->fiber);
        $forking->fiber->resume();

        self::assertSame([$gone, $connected, $gone], $this->reached);
    }

    /**
     * With telemetry on, each step reports entering and leaving its own
     * middleware, nested in list order; a middleware that answers itself
     * runs nothing inside it, and the pipeline holds nothing back for the
     * next request, which runs the whole chain again.
     */
    public function test_traced_steps_nest_in_order_and_a_short_circuit_runs_nothing_inside_it(): void
    {
        $recording = new RecordingTelemetry();
        $telemetry = new Telemetry($recording);
        $answering = new class () implements MiddlewareInterface {
            public bool $answers = true;

            #[\Override]
            public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
            {
                return $this->answers ? new Response(204) : $handler->handle($request);
            }
        };
        $middleware = [new ClassLevelMiddleware(), $answering, new RecordingMiddleware()];
        $connection = new GoneClientConnection();

        $first = $this->pipeline($middleware, $connection, $telemetry)->handle(new ServerRequest('GET', '/'));
        $answering->answers = false;
        $second = $this->pipeline($middleware, $connection, $telemetry)->handle(new ServerRequest('GET', '/'));

        self::assertSame([204, 200], [$first->getStatusCode(), $second->getStatusCode()]);
        self::assertSame([ClassLevelMiddleware::class, ClassLevelMiddleware::class, RecordingMiddleware::class], RecordingMiddleware::$log);
        self::assertSame([$connection], $this->reached);
        self::assertSame(
            [
                ['middlewareEntered', [ClassLevelMiddleware::class]],
                ['middlewareEntered', [$answering::class]],
                ['middlewareExited', [2, null]],
                ['middlewareExited', [1, null]],
                ['middlewareEntered', [ClassLevelMiddleware::class]],
                ['middlewareEntered', [$answering::class]],
                ['middlewareEntered', [RecordingMiddleware::class]],
                ['middlewareExited', [5, null]],
                ['middlewareExited', [4, null]],
                ['middlewareExited', [3, null]],
            ],
            $recording->calls,
        );
    }

    public function test_a_traced_middleware_failure_is_reported_on_exit_and_rethrown(): void
    {
        $recording = new RecordingTelemetry();
        $failure = new RuntimeException('middleware failed');
        $failing = new class ($failure) implements MiddlewareInterface {
            public function __construct(private RuntimeException $failure) {}

            #[\Override]
            public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
            {
                throw $this->failure;
            }
        };

        try {
            $this->pipeline([$failing], new GoneClientConnection(), new Telemetry($recording))
                ->handle(new ServerRequest('GET', '/'));
            self::fail('The middleware failure must propagate.');
        } catch (RuntimeException $e) {
            self::assertSame($failure, $e);
        }

        self::assertSame(
            [['middlewareEntered', [$failing::class]], ['middlewareExited', [1, $failure]]],
            $recording->calls,
        );
        self::assertSame([], $this->reached);
    }
}
