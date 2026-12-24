<?php

declare(strict_types=1);

namespace Kinetis\HttpServer;

use Closure;
use Kinetis\Http\TrustedProxies;
use Kinetis\ProcessSupervisor\DispatchChannel;
use Kinetis\ProcessSupervisor\ServerConfig;
use Kinetis\ProcessSupervisor\Supervisor;
use Kinetis\Runtime\ClientConnectionInterface;
use Kinetis\Runtime\RuntimeAdapterInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Revolt\EventLoop;

/**
 * Serves the Kernel over HTTP/1.1 straight from the Revolt event loop:
 * one process, many requests in flight, no TLS and no HTTP/2. The
 * connections are the ones the {@see Supervisor} hands this process
 * over its {@see DispatchChannel}, at most
 * {@see ServerConfig::$maxConnections} open at once.
 *
 * Each request runs on one Fiber from a
 * {@see \Kinetis\Async\RequestFiberPool}: the Kernel, a streamed
 * response's emitter and the release of the request scope all run
 * there, so the request's ORM sessions and transactions stay on the
 * Fiber that dispatched it.
 *
 * The request body is read whole before the Kernel runs, up to
 * `MAX_BODY_SIZE`; a request past it is refused with the `413`
 * `RequestBodyMiddleware` gives, before the body is read. The parser
 * ({@see RequestParser}) owns what else is refused.
 *
 * One timer per process sweeps every second: it refreshes the `Date`
 * header and closes a connection past its deadline:
 * {@see Connection::HEADER_TIMEOUT} from a request's first byte to its
 * header section's end, {@see Connection::BODY_TIMEOUT} without a body
 * byte, and {@see ServerConfig::$keepAliveTimeout} waiting for the
 * next request. A response, streamed or not, has no deadline; a
 * connection whose unsent response bytes wait
 * {@see ServerConfig::$writeTimeout} seconds without the client taking
 * any is closed as if the client had left, by that connection's own
 * timer, armed only while bytes are waiting.
 *
 * {@see HEALTH_PATH} answers `204` without reaching the Kernel, and a
 * `GET` or `HEAD` for a file under `APP_STATIC_ROOT` ({@see StaticFiles})
 * is answered from the file without reaching it either. {@see run()}
 * calls `$ready` once it accepts connections, which is how the
 * supervisor learns that this process booted.
 *
 * `SIGTERM` or `SIGINT` stops it: the channel closes, idle connections
 * close, in-flight requests get up to {@see ServerConfig::$shutdownTimeout}
 * seconds, and {@see run()} returns, after which
 * `HttpStartup::serve()` disposes the application and its pools.
 */
final readonly class HttpServerAdapter implements RuntimeAdapterInterface
{
    public const string HEALTH_PATH = '/__kinetis/health';

    /**
     * @param Closure(): void $ready called once the server accepts
     *     connections
     * @param ?StaticFiles $staticFiles the document root this process
     *     serves files from, when `APP_STATIC_ROOT` is set
     */
    public function __construct(
        private TrustedProxies $trustedProxies,
        private DispatchChannel $channel,
        private ServerConfig $config,
        private int $maxBodyBytes,
        private Closure $ready,
        private ?StaticFiles $staticFiles = null,
    ) {}

    /**
     * @param callable(ServerRequestInterface, ClientConnectionInterface): ResponseInterface $handler
     */
    #[\Override]
    public function run(callable $handler): void
    {
        $server = new Server(
            $handler(...),
            $this->maxBodyBytes,
            $this->trustedProxies,
            $this->channel,
            $this->config->maxConnections,
            $this->config->keepAliveTimeout,
            $this->config->writeTimeout,
            $this->staticFiles,
        );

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

        $sweep = EventLoop::unreference(EventLoop::repeat(1.0, $server->sweep(...)));

        try {
            EventLoop::queue($server->accept(...));
            ($this->ready)();
            $stop->suspend();

            if (!$server->stop($this->config->shutdownTimeout)) {
                error_log(sprintf(
                    'In-flight requests did not finish within APP_SHUTDOWN_TIMEOUT (%s s); shutting down.',
                    $this->config->shutdownTimeout,
                ));
            }
        } finally {
            EventLoop::cancel($sweep);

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
}
