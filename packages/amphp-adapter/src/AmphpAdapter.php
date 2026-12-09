<?php

declare(strict_types=1);

namespace Kinetis\AmphpAdapter;

use Amp\CancelledException;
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
use Kinetis\Http\Exception\UntrustedForwardedHeaderException;
use Kinetis\Http\Responses\ErrorResponse;
use Kinetis\Http\TrustedProxies;
use Kinetis\Logging\ErrorLogLogger;
use Kinetis\Runtime\ClientConnectionInterface;
use Kinetis\Runtime\RuntimeAdapterInterface;
use Kinetis\Runtime\StreamableResponseInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Revolt\EventLoop;
use Throwable;

use function Amp\async;

/**
 * Serves the Kernel from amphp's HTTP/1.1 server on Revolt: one process,
 * many requests in flight, each on the Fiber amphp starts for its
 * connection. Every request is mapped to PSR-7 on that Fiber and handed
 * to the Kernel there, so the request's ORM sessions and transactions
 * stay on the Fiber that dispatched it.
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
 * A {@see StreamableResponseInterface} is abandoned, which releases its
 * request scope, and answered with `501`
 * ({@see RuntimeAdapterInterface::STREAMING_NOT_SUPPORTED_MESSAGE}): an
 * emitter writes with `echo` and `flush()`, which under a CLI server
 * reach the process's standard output, not a client.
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
    ) {}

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
                new DefaultHttpDriverFactory($logger, bodySizeLimit: $this->config->bodySizeLimit),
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
        } finally {
            foreach ($signals as $id) {
                EventLoop::cancel($id);
            }
        }

        $this->drain($server);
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
     * the mapping and the refusals are testable against a fabricated
     * request, without a server in the loop.
     *
     * @param callable(ServerRequestInterface, ClientConnectionInterface): ResponseInterface $handler
     */
    public function respond(Request $request, callable $handler): Response
    {
        if ($request->getUri()->getPath() === self::HEALTH_PATH) {
            return new Response(204);
        }

        $body = new RequestBodyStream($request->getBody());

        try {
            $psr = MessageMapper::toServerRequest($request, $body, $this->trustedProxies);
        } catch (UntrustedForwardedHeaderException) {
            error_log('Rejected request: unreadable-forwarded-header');

            return MessageMapper::toAmphpResponse(
                ErrorResponse::create(400, RuntimeAdapterInterface::MALFORMED_BODY_MESSAGE),
                closeConnection: self::leavesBodyUnread($request, $body),
            );
        }

        try {
            $response = $handler($psr, new AmphpClientConnection($request->getClient()));
        } catch (Throwable $e) {
            // The Kernel answers its own failures; this is the boundary
            // for anything that escapes it, so one request's failure
            // never reaches the server or the next request.
            error_log(sprintf('Request handler failed: %s: %s', $e::class, $e->getMessage()));
            $response = ErrorResponse::create(500, 'Internal server error.');
        }

        if ($response instanceof StreamableResponseInterface) {
            // Abandoned, not dropped: releases the request scope the
            // emitter would have resolved from, on this request.
            $response->abandon();
            $response = ErrorResponse::create(501, RuntimeAdapterInterface::STREAMING_NOT_SUPPORTED_MESSAGE);
        }

        return MessageMapper::toAmphpResponse(
            $response,
            $request->getMethod() === 'HEAD',
            self::leavesBodyUnread($request, $body),
        );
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

    private static function leavesBodyUnread(Request $request, RequestBodyStream $body): bool
    {
        $declared = $request->hasHeader('transfer-encoding')
            || (int) ($request->getHeader('content-length') ?? '0') > 0;

        return $declared && !$body->isFullyRead();
    }
}
