<?php

declare(strict_types=1);

namespace Kinetis\HttpServer;

use Closure;
use Kinetis\Async\RequestFiberPool;
use Kinetis\Http\Responses\BufferedResponse;
use Kinetis\Http\TrustedProxies;
use Kinetis\ProcessSupervisor\DispatchChannel;
use Kinetis\Runtime\ClientConnectionInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Revolt\EventLoop;
use Revolt\EventLoop\Suspension;

/**
 * What one server process shares across its connections: the handler,
 * the Fibers requests run on, the limits, the static files, the `Date`
 * header the sweep refreshes, and the open connections themselves.
 *
 * Connections come from the {@see DispatchChannel}, one at a time and
 * never more than `$maxConnections` open at once; each one that closes is
 * reported back to the supervisor.
 *
 * @internal
 */
final class Server
{
    public readonly RequestFiberPool $fibers;

    /** Bytes a connection buffers while a request runs before it stops reading. */
    public readonly int $bufferCap;

    /** The `Date` header line, refreshed by the sweep. */
    public string $dateLine;

    public bool $stopping = false;

    /** @var array<int, Connection> */
    private array $connections = [];

    /** @var array<int, array{string, string}> status => its default reason phrase and the status line carrying it */
    private array $statusLines = [];

    /** @var Suspension<null>|null the accept loop, waiting for a connection to close */
    private ?Suspension $capacity = null;

    /** @var Suspension<bool>|null the drain, waiting for the last connection to close: true once it has, false at the timeout */
    private ?Suspension $drained = null;

    /**
     * @param Closure(ServerRequestInterface, ClientConnectionInterface): ResponseInterface $handler
     * @param float $idleTimeout seconds a kept-alive connection may wait for its next request
     * @param float $writeTimeout seconds a connection may hold unsent
     *     output without writing any of it before it is closed
     * @param ?StaticFiles $staticFiles what answers a `GET` or `HEAD`
     *     for a file before the handler, when `APP_STATIC_ROOT` is set
     */
    public function __construct(
        public readonly Closure $handler,
        public readonly int $maxBodyBytes,
        private readonly TrustedProxies $trustedProxies,
        private readonly DispatchChannel $channel,
        private readonly int $maxConnections,
        public readonly float $idleTimeout,
        public readonly float $writeTimeout,
        public readonly ?StaticFiles $staticFiles = null,
    ) {
        $this->fibers = new RequestFiberPool();
        $this->bufferCap = RequestParser::MAX_HEAD_BYTES + $maxBodyBytes + Connection::READ_BYTES;
        $this->dateLine = self::dateLine();
    }

    /**
     * Takes connections from the channel until it closes or the server
     * stops. Runs on a Fiber of its own.
     */
    public function accept(): void
    {
        while (!$this->stopping) {
            if (\count($this->connections) >= $this->maxConnections) {
                $this->capacity = EventLoop::getSuspension();
                $this->capacity->suspend();

                continue;
            }

            $stream = $this->channel->accept();

            if ($stream === null) {
                return;
            }

            stream_set_blocking($stream, false);
            stream_set_read_buffer($stream, 0);
            stream_set_write_buffer($stream, 0);
            $connection = new Connection($this, $stream);
            $this->connections[spl_object_id($connection)] = $connection;
        }
    }

    /** The per-second sweep: the `Date` header, and every connection's deadline. */
    public function sweep(): void
    {
        $this->dateLine = self::dateLine();
        $now = microtime(true);

        foreach ($this->connections as $connection) {
            $connection->expire($now);
        }
    }

    /**
     * The status line for $status and $reason. Only a line carrying the
     * status's default reason phrase is kept, beside that phrase, so the
     * cache holds at most one line per status and nothing a request or an
     * application chose; a line with any other phrase is rendered each
     * time. A cached status answers with one comparison.
     */
    public function statusLine(int $status, string $reason): string
    {
        $cached = $this->statusLines[$status] ?? null;

        if ($cached !== null && $cached[0] === $reason) {
            return $cached[1];
        }

        $line = "HTTP/1.1 {$status} {$reason}\r\n";

        if ($cached === null && $reason === BufferedResponse::defaultPhrase($status)) {
            $this->statusLines[$status] = [$reason, $line];
        }

        return $line;
    }

    public function forget(Connection $connection): void
    {
        unset($this->connections[spl_object_id($connection)]);
        $this->channel->closed();

        $capacity = $this->capacity;
        $this->capacity = null;
        $capacity?->resume();

        if ($this->connections === [] && $this->drained !== null) {
            $drained = $this->drained;
            $this->drained = null;
            $drained->resume(true);
        }
    }

    /**
     * Stops accepting and closes every idle connection, then waits up to
     * $timeout seconds for the others to finish their request.
     *
     * @return bool whether every connection finished in time
     */
    public function stop(float $timeout): bool
    {
        $this->stopping = true;
        $this->channel->close();

        $capacity = $this->capacity;
        $this->capacity = null;
        $capacity?->resume();

        foreach ($this->connections as $connection) {
            $connection->stop();
        }

        if ($this->connections === []) {
            return true;
        }

        /** @var Suspension<bool> $drained */
        $drained = EventLoop::getSuspension();
        $this->drained = $drained;
        $timer = EventLoop::delay($timeout, static fn () => $drained->resume(false));
        $finished = $drained->suspend();
        EventLoop::cancel($timer);
        $this->drained = null;

        foreach ($this->connections as $connection) {
            $connection->close();
        }

        return $finished;
    }

    /**
     * The PSR-7 request for $head, with the scheme and authority settled
     * the way the other runtimes settle them: the scheme this listener
     * serves (`http`), moved by `X-Forwarded-Proto` only from a peer
     * {@see TrustedProxies} trusts, and the authority the request names.
     *
     * @throws \Kinetis\Http\Exception\UntrustedForwardedHeaderException
     * @throws \InvalidArgumentException for an authority no URI can hold
     */
    public function request(Connection $connection, ParsedHead $head, string $body): ServerRequestInterface
    {
        $proto = $head->headerNames['x-forwarded-proto'] ?? null;
        $scheme = $proto === null
            ? 'http'
            : ($this->trustedProxies->forwardedScheme($connection->addresses()[0], $head->headers[$proto][0] ?? '') ?? 'http');

        if ($head->authority !== null) {
            self::assertPort($head->authority);
        }

        return new NativeServerRequest($head, $body, $connection, $scheme, microtime(true));
    }

    /**
     * Refuses the one authority the parser admits that no URI can hold, a
     * port past 65535, before the request is built rather than when its
     * URI first is. `parse_url()` also refuses a port of more than five
     * digits, leading zeros included, so that is refused too.
     *
     * @throws \InvalidArgumentException
     */
    private static function assertPort(string $authority): void
    {
        $colon = strrpos($authority, ':');

        if ($colon === false) {
            return;
        }

        // At most four characters after the last colon cannot be a port
        // past 65535, nor more than five digits, so the common case stops
        // here; only a longer tail needs the IP-literal check and a parse.
        $length = \strlen($authority) - $colon - 1;

        if ($length < 5 || $colon < (int) strrpos($authority, ']')) {
            return;
        }

        $port = substr($authority, $colon + 1);

        if ($length > 5 || (int) $port > 0xFFFF) {
            throw new \InvalidArgumentException("Invalid port: {$port}");
        }
    }

    private static function dateLine(): string
    {
        return 'Date: ' . gmdate('D, d M Y H:i:s') . " GMT\r\n";
    }
}
