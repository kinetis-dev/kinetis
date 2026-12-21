<?php

declare(strict_types=1);

namespace Kinetis\AmphpAdapter;

use Amp\ByteStream\Pipe;
use Amp\ByteStream\ReadableBuffer;
use Amp\ByteStream\ReadableStream;
use Amp\CancelledException;
use Amp\Http\Server\Driver\Client;
use Amp\Http\Server\Driver\ConnectionLimitingServerSocketFactory;
use Amp\Http\Server\Driver\DefaultHttpDriverFactory;
use Amp\Http\Server\Driver\SocketClientFactory;
use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler\ClosureRequestHandler;
use Amp\Http\Server\Response;
use Amp\Http\Server\SocketHttpServer;
use Amp\Socket\ServerSocketFactory;
use Amp\Sync\LocalSemaphore;
use Amp\TimeoutCancellation;
use Closure;
use Kinetis\Async\RequestFiberPool;
use Kinetis\Http\Exception\UntrustedForwardedHeaderException;
use Kinetis\Http\Responses\ErrorResponse;
use Kinetis\Http\TrustedProxies;
use Kinetis\Logging\ErrorLogLogger;
use Kinetis\ProcessSupervisor\ServerConfig;
use Kinetis\ProcessSupervisor\Supervisor;
use Kinetis\Runtime\ClientConnectionInterface;
use Kinetis\Runtime\Exception\ClientGoneException;
use Kinetis\Runtime\RuntimeAdapterInterface;
use Kinetis\Runtime\StreamableResponseInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Revolt\EventLoop;
use Revolt\EventLoop\Suspension;
use SplObjectStorage;
use Throwable;
use WeakMap;

use function Amp\async;

/**
 * Serves the Kernel from amphp's HTTP/1.1 server on Revolt: one process,
 * many requests in flight. HTTP/1.1 only: the server listens without
 * TLS and neither upgrades to nor accepts HTTP/2.
 *
 * Each request runs on one Fiber, taken by {@see respond()} from a
 * {@see RequestFiberPool} of parked Fibers: the Kernel, a streamed
 * response's emitter and the release of the request scope all run there,
 * so the request's ORM sessions and transactions stay on the Fiber that
 * dispatched it. The Fiber parks for the next request only once the
 * request scope is released.
 *
 * The server is amphp's raw `SocketHttpServer` with no amphp middleware:
 * no compression, no forwarded-header handling ({@see TrustedProxies} is
 * the one authority on client address and scheme), no form parsing
 * (`RequestBodyMiddleware` is), and no method restriction (the Kernel's
 * `405` with `Allow` is). Connections are capped per process at
 * {@see ServerConfig::$maxConnections}. Its drivers write each
 * connection through {@see CoalescingWritableStream}, so a response's
 * header block and buffered body leave in one `send()`.
 *
 * The request body is streamed to the Kernel as the client sends it
 * ({@see RequestBodyStream}). A response sent before the body was read
 * closes the connection.
 *
 * A {@see StreamableResponseInterface} is sent as it is written: its
 * status and headers first, then each write as a chunk, through a pipe
 * that holds at most {@see STREAM_BUFFER_BYTES} before the emitter
 * waits for the client. A client that leaves fails the emitter's next
 * write with a `ClientGoneException`, recorded at `info`. An emitter
 * that fails closes the connection, so the body ends truncated rather
 * than complete. A streamed body silent for {@see STREAM_TIMEOUT}
 * seconds is closed by amphp.
 *
 * {@see HEALTH_PATH} answers `204` without reaching the Kernel. A
 * process starts serving only once the application has booted and its
 * database pool is warm, so an answer there means this process is ready.
 * {@see run()} calls `$ready` once the server accepts connections, which
 * is how the {@see Supervisor} learns that this process booted.
 *
 * The event loop runs for the whole life of {@see run()}, so whatever a
 * finished request leaves queued (an unsettled stream's scope release,
 * a cancelled connection's close) runs on the loop's next turns without
 * a turn given per request.
 *
 * `SIGTERM` or `SIGINT` stops it: the listener closes, in-flight
 * requests get up to {@see ServerConfig::$shutdownTimeout} seconds, and
 * {@see run()} returns, after which `HttpStartup::serve()` disposes the
 * application and its pools whether or not every request finished.
 */
final readonly class AmphpAdapter implements RuntimeAdapterInterface
{
    public const string HEALTH_PATH = '/__kinetis/health';

    /**
     * Bytes of a streamed body that may wait between the emitter and the
     * connection before a write suspends the emitter.
     */
    public const int STREAM_BUFFER_BYTES = 65_536;

    /**
     * Seconds amphp waits for a streamed body's next chunk, and for the
     * next request on an idle keep-alive connection, before closing the
     * connection. Above the 15 s heartbeat of an event stream, so a
     * stream that only sends heartbeats stays open.
     */
    public const int STREAM_TIMEOUT = 30;

    /**
     * The pipe sources of the streams in flight on each connection, which
     * that connection's one close hook closes. Held weakly by connection,
     * so a connection that ends takes its entry with it, and each stream
     * removes its own source when it ends, so a kept-alive connection
     * holds what its streams in flight need, not what every stream it
     * served left behind.
     *
     * @var WeakMap<Client, SplObjectStorage<ReadableStream, null>>
     */
    private WeakMap $streams;

    private RequestFiberPool $fibers;

    /**
     * @param string $address the address $sockets listens on, as
     *     `host:port`, which amphp names its server by
     * @param Closure(): void $ready called once the server accepts
     *     connections
     */
    public function __construct(
        private TrustedProxies $trustedProxies,
        private ServerSocketFactory $sockets,
        private string $address,
        private ServerConfig $config,
        private Closure $ready,
    ) {
        $this->streams = new WeakMap();
        $this->fibers = new RequestFiberPool();
    }

    /**
     * @param callable(ServerRequestInterface, ClientConnectionInterface): ResponseInterface $handler
     */
    #[\Override]
    public function run(callable $handler): void
    {
        $logger = new WarningLogger(new ErrorLogLogger());
        /** @var positive-int $connections ServerConfig refuses anything below 1. */
        $connections = $this->config->maxConnections;
        $server = new SocketHttpServer(
            $logger,
            new ConnectionLimitingServerSocketFactory(new LocalSemaphore($connections), $this->sockets),
            new SocketClientFactory($logger),
            allowedMethods: null,
            httpDriverFactory: new CoalescingHttpDriverFactory(
                new DefaultHttpDriverFactory(
                    $logger,
                    streamTimeout: self::STREAM_TIMEOUT,
                    bodySizeLimit: $this->config->bodySizeLimit,
                ),
            ),
        );
        $server->expose($this->address);

        $stop = EventLoop::getSuspension();
        $stopping = false;
        $signals = [];

        foreach ([\SIGTERM, \SIGINT] as $signal) {
            $signals[] = EventLoop::onSignal($signal, static function () use ($stop, &$stopping): void {
                if (!$stopping) {
                    $stopping = true;
                    $stop->resume();
                }
            });
        }

        try {
            $server->start(
                new ClosureRequestHandler(fn (Request $request): Response => $this->respond($request, $handler)),
                new KinetisErrorHandler(),
            );
            ($this->ready)();
            $stop->suspend();
            $this->drain($server);
        } finally {
            // Held through the drain: cancelling a signal's last watcher
            // restores its default disposition, so a second SIGTERM or
            // SIGINT (the supervisor forwarding one after a signal to the
            // whole process group) would end the process mid-drain. While
            // they are held, $stopping turns it into a no-op.
            foreach ($signals as $id) {
                EventLoop::cancel($id);
            }
        }
    }

    #[\Override]
    public function collectsCyclesAfterRequest(): bool
    {
        // Requests overlap, so a full collection after one would pause
        // every other request in flight. PHP's own collector runs when
        // its root buffer fills.
        return false;
    }

    /**
     * One request, from amphp's request to amphp's response. Public so
     * the mapping, the Fiber hand-off and the streamed path are testable
     * against a fabricated request, without a server in the loop.
     *
     * Runs on amphp's Fiber for the request (D). The request is mapped to
     * PSR-7 here, then D hands the rest to a pooled Fiber (F), which runs
     * the Kernel, the emitter of a streamed response and the release of
     * the request scope, so everything the request's services do happens
     * on F. F hands its response back through `$deliver`: a buffered
     * response completes before F returns control, and D returns it
     * without suspending. D waits on a suspension only when F suspends
     * before it has a response. F parks again once all of that is done:
     * after dispatch and the scope release for a buffered response, after
     * the stream ends and the scope release for a streamed one.
     *
     * @param callable(ServerRequestInterface, ClientConnectionInterface): ResponseInterface $handler
     */
    public function respond(Request $request, callable $handler): Response
    {
        if ($request->getUri()->getPath() === self::HEALTH_PATH) {
            return new Response(204);
        }

        $body = new RequestBodyStream(self::declaresBody($request) ? $request->getBody() : null);

        try {
            $psr = MessageMapper::toServerRequest($request, $body, $this->trustedProxies);
        } catch (UntrustedForwardedHeaderException | UnreadableHostException $e) {
            error_log('Rejected request: ' . ($e instanceof UnreadableHostException ? 'unreadable-host' : 'unreadable-forwarded-header'));

            return MessageMapper::toAmphpResponse(
                ErrorResponse::create(400, RuntimeAdapterInterface::MALFORMED_BODY_MESSAGE),
                closeConnection: !$body->isFullyRead(),
            );
        }

        $delivered = null;
        /** @var Suspension<null>|null $waiting */
        $waiting = null;
        $deliver = static function (Response $response) use (&$delivered, &$waiting): void {
            $delivered = $response;
            $waiting?->resume();
        };

        $this->fibers->run(function () use ($request, $psr, $body, $handler, $deliver, &$delivered): void {
            try {
                $this->serve($request, $psr, $body, $handler, $deliver);
            } catch (Throwable $e) {
                // Nothing may escape F: a throw after F was resumed from
                // the event loop would surface in the loop itself, and F
                // would end instead of parking.
                error_log(sprintf('Request handler failed: %s: %s', $e::class, $e->getMessage()));

                if ($delivered === null) {
                    $deliver(MessageMapper::toAmphpResponse(ErrorResponse::create(500, 'Internal server error.')));
                }
            }
        });

        if ($delivered === null) {
            $waiting = EventLoop::getSuspension();
            $waiting->suspend();
        }

        /** @var Response $delivered set by F before it resumes this Fiber */
        return $delivered;
    }

    /**
     * Runs on F: the Kernel, then either the buffered response or the
     * streamed one.
     *
     * @param callable(ServerRequestInterface, ClientConnectionInterface): ResponseInterface $handler
     * @param Closure(Response): void $deliver
     */
    private function serve(
        Request $request,
        ServerRequestInterface $psr,
        RequestBodyStream $body,
        callable $handler,
        Closure $deliver,
    ): void {
        try {
            $response = $handler($psr, new AmphpClientConnection($request->getClient()));
        } catch (Throwable $e) {
            // The Kernel answers its own failures; this is the boundary
            // for anything that escapes it, so one request's failure
            // never reaches the server or the next request.
            error_log(sprintf('Request handler failed: %s: %s', $e::class, $e->getMessage()));
            $response = ErrorResponse::create(500, 'Internal server error.');
        }

        $head = $request->getMethod() === 'HEAD';
        // A body the request declared and the application left unread
        // would be parsed as the next request; one it never declared is
        // fully read from the start.
        $closeConnection = !$body->isFullyRead();

        if (!$response instanceof StreamableResponseInterface) {
            $deliver(MessageMapper::toAmphpResponse($response, $head, $closeConnection));

            return;
        }

        $status = $response->getStatusCode();

        if ($head || $status < 200 || $status === 204 || $status === 304) {
            // amphp sends no body for these, so nothing would read what
            // the emitter writes: the head goes out as a stream's would,
            // and the stream is settled without its body.
            $response->abandon();
            $deliver(MessageMapper::toAmphpResponse($response, $head, $closeConnection, new ReadableBuffer()));

            return;
        }

        $this->stream($request->getClient(), $response, $closeConnection, $deliver);
    }

    /**
     * Runs on F, the Fiber that dispatched the request: hands D a
     * response whose body is a pipe, waits until D has sent the head,
     * then runs the emitter, which writes into the pipe.
     *
     * At most {@see STREAM_BUFFER_BYTES} wait in the pipe; past that a
     * write suspends F until the connection takes them. A body that
     * ends is ended. One that fails closes the connection before the
     * pipe, so amphp never writes the chunked terminator and the client
     * sees a truncated body, not a complete one. A response that fails
     * before its emitter runs is abandoned, so its request scope is
     * released here, on F, before F can serve another request.
     *
     * @param Closure(Response): void $deliver
     */
    private function stream(
        Client $client,
        ResponseInterface&StreamableResponseInterface $response,
        bool $closeConnection,
        Closure $deliver,
    ): void {
        $pipe = new Pipe(self::STREAM_BUFFER_BYTES);
        $source = $pipe->getSource();
        $sink = $pipe->getSink();

        // amphp does not close a response body when its client leaves;
        // the connection's close hook closes the source, which fails the
        // emitter's next write.
        $inFlight = $this->streamsOn($client);
        $inFlight[$source] = null;

        try {
            $deliver(MessageMapper::toAmphpResponse($response, false, $closeConnection, $source));

            // D sends the head in the microtasks that follow; a deferred
            // callback runs after them.
            $headSent = EventLoop::getSuspension();
            EventLoop::defer(static fn () => $headSent->resume());
            $headSent->suspend();

            try {
                ($response->getEmitter())(new AmphpResponseWriter($sink));
                $sink->end();
            } catch (ClientGoneException) {
                (new ErrorLogLogger())->info('Client left during a streamed response.');
            } catch (Throwable $e) {
                error_log(sprintf(
                    'Streamed response emitter failed after the status and headers were sent; the connection is closed: %s: %s in %s:%d',
                    $e::class,
                    $e->getMessage(),
                    $e->getFile(),
                    $e->getLine(),
                ));
                $client->close();
            }
        } finally {
            $sink->close();
            unset($inFlight[$source]);
            // Releases nothing once the emitter has run.
            $response->abandon();
        }
    }

    /**
     * The sources of the streams in flight on $client's connection, with
     * the one close hook that closes them registered on first use. The
     * hook holds the set and not the connection, so the entry still goes
     * when the connection does.
     *
     * @return SplObjectStorage<ReadableStream, null>
     */
    private function streamsOn(Client $client): SplObjectStorage
    {
        $inFlight = $this->streams[$client] ?? null;

        if ($inFlight === null) {
            /** @var SplObjectStorage<ReadableStream, null> $inFlight */
            $inFlight = new SplObjectStorage();
            $this->streams[$client] = $inFlight;
            $client->onClose(static function () use ($inFlight): void {
                foreach (clone $inFlight as $source) {
                    $source->close();
                }
            });
        }

        return $inFlight;
    }

    /**
     * Stops accepting, then waits for in-flight requests up to the
     * shutdown timeout. A request still running after that is cut when
     * the process exits.
     */
    private function drain(SocketHttpServer $server): void
    {
        $stopped = async($server->stop(...));

        try {
            $stopped->await(new TimeoutCancellation($this->config->shutdownTimeout));
        } catch (CancelledException) {
            error_log(sprintf(
                'In-flight requests did not finish within APP_SHUTDOWN_TIMEOUT (%s s); shutting down.',
                $this->config->shutdownTimeout,
            ));
        } catch (Throwable $e) {
            error_log(sprintf('Stopping the HTTP server failed: %s: %s', $e::class, $e->getMessage()));
        }
    }

    private static function declaresBody(Request $request): bool
    {
        return $request->hasHeader('transfer-encoding')
            || (int) ($request->getHeader('content-length') ?? '0') > 0;
    }
}
