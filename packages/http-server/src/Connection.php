<?php

declare(strict_types=1);

namespace Kinetis\HttpServer;

use Amp\File\File;
use Kinetis\Http\Exception\UntrustedForwardedHeaderException;
use Kinetis\Http\Middleware\Exception\BodyTooLargeException;
use Kinetis\Http\Responses\BufferedResponse;
use Kinetis\Http\Responses\ErrorResponse;
use Kinetis\Logging\ErrorLogLogger;
use Kinetis\Runtime\ClientConnectionInterface;
use Kinetis\Runtime\Exception\ClientGoneException;
use Kinetis\Runtime\RuntimeAdapterInterface;
use Kinetis\Runtime\StreamableResponseInterface;
use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Revolt\EventLoop;
use Revolt\EventLoop\Suspension;
use Throwable;

/**
 * One client connection: reads requests, runs each on a pooled Fiber,
 * and writes the responses, one request in flight at a time.
 *
 * Its read watcher is registered once and stays enabled: each readiness
 * is one `fread()` of up to {@see READ_BYTES}, and the buffer is parsed
 * before the connection waits again. Bytes that arrive while a request
 * runs are buffered for the next one, so a client that leaves is seen
 * at once; only a buffer reaching its cap disables the watcher, until
 * the request in flight is done. After a response is queued the buffer
 * is parsed again, so pipelined requests are answered without another
 * read.
 *
 * A buffered response leaves in one write; what the socket does not
 * take waits for it to become writable, and no further request is
 * started until it has. A streamed response's head is queued before its
 * emitter runs, its body is chunked on a kept-alive connection and ends
 * with the connection otherwise, and a write past {@see OUTBOX_BYTES}
 * suspends the emitter until the client has taken enough.
 *
 * A request for a file under the static root ({@see StaticFiles}) is
 * answered on its request's Fiber before the handler is reached: the
 * head with the file's length, then the file in reads of
 * {@see FILE_READ_BYTES}, each waiting as a streamed body's writes do.
 *
 * As the request's {@see ClientConnectionInterface}, it reports the
 * client gone once the connection is closed, from either end.
 *
 * @internal
 */
final class Connection implements ClientConnectionInterface
{
    public const int READ_BYTES = 65_536;

    /** Bytes a streamed body may queue before a write suspends the emitter. */
    public const int OUTBOX_BYTES = 65_536;

    /** Bytes of a static file read at once. */
    public const int FILE_READ_BYTES = 65_536;

    /** Seconds from a request's first byte to the end of its header section. */
    public const float HEADER_TIMEOUT = 10.0;

    /** Seconds a request body may go without a byte arriving. */
    public const float BODY_TIMEOUT = 30.0;

    /** Seconds a refused request's connection keeps reading, and dropping, what its client still sends. */
    private const float LINGER_TIMEOUT = 2.0;

    /** The headers whose lines this server writes itself, from what it sends. */
    private const array FRAMING = ['content-length' => true, 'transfer-encoding' => true, 'connection' => true];

    private const int IDLE = 0;

    private const int HEAD = 1;

    private const int BODY = 2;

    private const int BUSY = 3;

    private const int LINGER = 4;

    private readonly string $readable;

    private ?string $writable = null;

    /**
     * The timer that closes a connection whose unsent output went
     * {@see Server::$writeTimeout} seconds without a byte written: armed
     * when a write leaves output queued, cancelled when it drains.
     */
    private ?string $stall = null;

    /** When the queued output last made progress, for {@see $stall}. */
    private float $wroteAt = 0.0;

    private string $buffer = '';

    private string $outbox = '';

    /** The head of the request being read, once its header section is complete. */
    private ?ParsedHead $head = null;

    /** How far the chunked body of that request has been decoded. */
    private ?ChunkedBody $chunked = null;

    private bool $continued = false;

    private int $state = self::IDLE;

    /** When the deadline of the current state started counting. */
    private float $since;

    /** A request is in flight. */
    private bool $busy = false;

    /** The read watcher is disabled until the request in flight is done. */
    private bool $paused = false;

    /** process() is on the stack. */
    private bool $processing = false;

    /** No further request: close once what is queued is written. */
    private bool $closing = false;

    /** A refusal was queued: once it is written, stop sending and drop what arrives. */
    private bool $lingering = false;

    private bool $closed = false;

    /** @var Suspension<null>|null an emitter waiting for the queued bytes to drain */
    private ?Suspension $drained = null;

    /** @var array{?string, ?int, ?string, ?int}|null remote address and port, local address and port */
    private ?array $addresses = null;

    /**
     * @param resource $stream
     */
    public function __construct(
        private readonly Server $server,
        private $stream,
    ) {
        $this->since = microtime(true);
        $this->readable = EventLoop::onReadable($stream, $this->onReadable(...));
    }

    #[\Override]
    public function isGone(): bool
    {
        return $this->closed;
    }

    /** @return array{?string, ?int, ?string, ?int} remote address and port, local address and port */
    public function addresses(): array
    {
        return $this->addresses ??= [
            ...self::address(@stream_socket_get_name($this->stream, true)),
            ...self::address(@stream_socket_get_name($this->stream, false)),
        ];
    }

    /**
     * Closes this connection once a sweep finds the deadline of its state
     * passed.
     */
    public function expire(float $now): void
    {
        $timeout = match ($this->state) {
            self::HEAD => self::HEADER_TIMEOUT,
            self::BODY => self::BODY_TIMEOUT,
            self::IDLE => $this->server->idleTimeout,
            self::LINGER => self::LINGER_TIMEOUT,
            default => null,
        };

        if ($timeout !== null && $now - $this->since > $timeout) {
            $this->close();
        }
    }

    /**
     * Stops taking requests: an idle connection closes now, one with a
     * request in flight once that request's response is written.
     */
    public function stop(): void
    {
        if (!$this->busy && $this->outbox === '') {
            $this->close();

            return;
        }

        $this->closing = true;
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;
        EventLoop::cancel($this->readable);

        if ($this->writable !== null) {
            EventLoop::cancel($this->writable);
            $this->writable = null;
        }

        if ($this->stall !== null) {
            EventLoop::cancel($this->stall);
            $this->stall = null;
        }

        @fclose($this->stream);
        $this->buffer = $this->outbox = '';
        $this->head = null;
        $this->chunked = null;

        $drained = $this->drained;
        $this->drained = null;
        $drained?->resume();

        // A request still running keeps the connection counted: its slot,
        // the supervisor's count and the drain are released by its end,
        // in finished(), not by its client leaving.
        if (!$this->busy) {
            $this->server->forget($this);
        }
    }

    /**
     * Writes one piece of a streamed body, chunk-framed when $chunked,
     * and waits while more than {@see OUTBOX_BYTES} are queued.
     *
     * @throws ClientGoneException once the connection is closed
     */
    public function send(string $bytes, bool $chunked): void
    {
        if ($this->closed) {
            throw new ClientGoneException();
        }

        $this->write($chunked ? dechex(\strlen($bytes)) . "\r\n" . $bytes . "\r\n" : $bytes);

        while (!$this->closed && \strlen($this->outbox) > self::OUTBOX_BYTES) {
            $this->drained = EventLoop::getSuspension();
            $this->drained->suspend();
        }

        if ($this->closed) {
            throw new ClientGoneException();
        }
    }

    private function onReadable(): void
    {
        $bytes = @fread($this->stream, self::READ_BYTES);

        if ($bytes === false || $bytes === '') {
            if ($bytes === false || feof($this->stream)) {
                $this->close();
            }

            return;
        }

        if ($this->lingering) {
            return;
        }

        $this->buffer .= $bytes;

        if ($this->busy || $this->outbox !== '') {
            if (\strlen($this->buffer) >= $this->server->bufferCap) {
                EventLoop::disable($this->readable);
                $this->paused = true;
            }

            return;
        }

        if ($this->state === self::BODY) {
            $this->since = microtime(true);
        }

        $this->processGuarded();
    }

    private function onWritable(): void
    {
        try {
            $this->flush();

            if ($this->drained !== null && \strlen($this->outbox) <= self::OUTBOX_BYTES) {
                $drained = $this->drained;
                $this->drained = null;
                $drained->resume();
            }

            if (!$this->busy && $this->outbox === '') {
                $this->resumeReading();
                $this->process();
            }
        } catch (Throwable $e) {
            $this->failed($e);
        }
    }

    private function resumeReading(): void
    {
        if ($this->paused && !$this->closed) {
            $this->paused = false;
            EventLoop::enable($this->readable);
        }
    }

    /**
     * Runs process() from the event loop, which no throw may reach: one
     * there would end the loop and with it every request in the process.
     */
    private function processGuarded(): void
    {
        try {
            $this->process();
        } catch (Throwable $e) {
            $this->failed($e);
        }
    }

    private function failed(Throwable $e): void
    {
        error_log(sprintf('HTTP connection failed: %s: %s', $e::class, $e->getMessage()));
        $this->close();
    }

    /**
     * Starts every request the buffer holds whole, one after another while
     * each finishes and is written at once.
     */
    private function process(): void
    {
        if ($this->processing) {
            return;
        }

        $this->processing = true;

        try {
            while (!$this->busy && !$this->closed && $this->outbox === '') {
                if ($this->closing || $this->server->stopping) {
                    $this->close();

                    return;
                }

                if ($this->buffer === '') {
                    $this->wait(self::IDLE);

                    return;
                }

                $head = $this->head ?? RequestParser::head($this->buffer);

                if (!$head instanceof ParsedHead) {
                    if ($head === null) {
                        $this->wait(self::HEAD);
                    } else {
                        $this->refuse($head);
                    }

                    return;
                }

                $this->head = $head;
                if ($head->chunked) {
                    $this->chunked ??= new ChunkedBody($head->length);
                }

                $body = RequestParser::body($head, $this->buffer, $this->server->maxBodyBytes, $this->chunked);

                if ($body === null) {
                    // The chunks decoded so far are held in $this->chunked,
                    // so their bytes on the wire go: chunk framing, which
                    // the body limit does not count, never accumulates.
                    if ($this->chunked !== null && $this->chunked->position > $head->length) {
                        $this->buffer = substr($this->buffer, 0, $head->length) . substr($this->buffer, $this->chunked->position);
                        $this->chunked->position = $head->length;
                    }

                    if ($head->expectsContinue && !$this->continued) {
                        $this->continued = true;
                        $this->write("HTTP/1.1 100 Continue\r\n\r\n");
                    }

                    $this->wait(self::BODY);

                    return;
                }

                if (!\is_array($body)) {
                    $this->refuse($body);

                    return;
                }

                $this->buffer = (string) substr($this->buffer, $head->length + $body[1]);
                $this->head = null;
                $this->chunked = null;
                $this->continued = false;
                $this->dispatch($head, $body[0]);
            }
        } finally {
            $this->processing = false;
        }
    }

    private function wait(int $state): void
    {
        if ($this->state !== $state) {
            $this->state = $state;
            $this->since = microtime(true);
        }
    }

    private function dispatch(ParsedHead $head, string $body): void
    {
        if ($head->path === HttpServerAdapter::HEALTH_PATH) {
            $this->write($this->serializeHead(new BufferedResponse(204), null, false, !$head->keepAlive));
            $this->closing = $this->closing || !$head->keepAlive;

            return;
        }

        try {
            $request = $this->server->request($this, $head, $body);
        } catch (UntrustedForwardedHeaderException | \InvalidArgumentException $e) {
            error_log('Rejected request: ' . ($e instanceof UntrustedForwardedHeaderException ? 'unreadable-forwarded-header' : 'unreadable-host'));
            $this->respondBuffered(ErrorResponse::create(400, RuntimeAdapterInterface::MALFORMED_BODY_MESSAGE), $head);

            return;
        }

        $this->busy = true;
        $this->state = self::BUSY;
        $this->server->fibers->run(fn () => $this->serve($request, $head));
    }

    /**
     * Runs on the request's pooled Fiber: a static file, or else the
     * handler, the response and, for a stream, its emitter, so everything
     * the request's services do happens on the Fiber that dispatched it.
     * Nothing escapes: a throw from a Fiber the loop resumed would end the
     * loop.
     */
    private function serve(\Psr\Http\Message\ServerRequestInterface $request, ParsedHead $head): void
    {
        try {
            if ($this->serveFile($head)) {
                return;
            }

            try {
                $response = ($this->server->handler)($request, $this);
            } catch (Throwable $e) {
                // The Kernel answers its own failures; this is the boundary
                // for anything that escapes it.
                error_log(sprintf('Request handler failed: %s: %s', $e::class, $e->getMessage()));
                $response = ErrorResponse::create(500, 'Internal server error.');
            }

            $this->respond($response, $head);
        } catch (Throwable $e) {
            error_log(sprintf('Request handler failed: %s: %s', $e::class, $e->getMessage()));
            $this->close();
        } finally {
            $this->finished();
        }
    }

    /**
     * Answers $head from the static root when it names a regular file
     * there: true once answered, false to hand the request to the
     * handler. Nothing about the path or a filesystem failure reaches the
     * client or the log.
     */
    private function serveFile(ParsedHead $head): bool
    {
        $files = $this->server->staticFiles;

        if ($files === null || ($head->method !== 'GET' && $head->method !== 'HEAD')) {
            return false;
        }

        $target = $files->resolve($head->path);

        if ($target === null) {
            return false;
        }

        [$path, $type, $decoded] = $target;

        try {
            $status = $files->files->getStatus($path);
        } catch (Throwable) {
            return false;
        }

        // A directory, FIFO or device is the application's.
        if ($status === null || ((int) $status['mode'] & 0o170000) !== 0o100000) {
            return false;
        }

        /** @var array<string, int> $status */
        [$response, $length, $offset] = $files->respond($head, $decoded, $type, $status['size'], $status['mtime']);
        $close = $this->closesAfter($response, $head);

        if ($offset === null || $length === 0) {
            $this->write($this->serializeHead($response, $length, false, $close));
            $this->closing = $this->closing || $close;

            return true;
        }

        try {
            $file = $files->files->openFile($path, 'r');
        } catch (Throwable) {
            // Gone since the stat, and nothing is written yet.
            return false;
        }

        try {
            $this->sendFile($files, $path, $status, $file, $response, $offset, (int) $length, $close);
        } finally {
            $file->close();
        }

        return true;
    }

    /**
     * Writes the head declaring $length bytes, then that many bytes of
     * $file from $offset, each read waiting while more than
     * {@see OUTBOX_BYTES} are queued. A file that ends early, or changes
     * from what $status describes, closes the connection once what was
     * read before is written, so the client sees a body shorter than
     * declared and never a response after it.
     *
     * @param array<string, int> $status the stat the head was built from
     */
    private function sendFile(StaticFiles $files, string $path, array $status, File $file, BufferedResponse $response, int $offset, int $length, bool $close): void
    {
        $this->write($this->serializeHead($response, $length, false, $close));

        try {
            $file->seek($offset);

            while ($length > 0) {
                $bytes = $file->read(length: min(self::FILE_READ_BYTES, $length));

                // ext-eio answers a read with as many bytes as were asked
                // for, past the end of a file that shrank too, filled from
                // whatever its buffer held: a chunk leaves only while the
                // file is still the one the head describes.
                if ($bytes === null || !$files->unchanged($path, $status)) {
                    break;
                }

                $this->send($bytes, false);
                $length -= \strlen($bytes);
            }
        } catch (ClientGoneException) {
            return;
        } catch (Throwable) {
            error_log('Reading a static file failed; the connection is closed.');
            $this->close();

            return;
        }

        $this->closing = $this->closing || $close || $length > 0;
    }

    private function finished(): void
    {
        $this->busy = false;

        if ($this->closed) {
            $this->server->forget($this);

            return;
        }

        $this->resumeReading();

        if (!$this->processing) {
            if ($this->buffer === '' && $this->outbox === '' && !$this->closing && !$this->server->stopping) {
                // Nothing to start, write or close: process() would only
                // wait, and the next bytes reach onReadable(), which
                // starts their request itself.
                $this->wait(self::IDLE);

                return;
            }

            // Off this Fiber, so a pipelined request starts on a Fiber of
            // its own rather than inside this one.
            EventLoop::queue($this->processGuarded(...));
        }
    }

    private function respond(ResponseInterface $response, ParsedHead $head): void
    {
        if (!$response instanceof StreamableResponseInterface) {
            $this->respondBuffered($response, $head);

            return;
        }

        $status = $response->getStatusCode();
        $close = $this->closesAfter($response, $head);

        if ($head->method === 'HEAD' || $status < 200 || $status === 204 || $status === 304) {
            // No body goes out for these, so nothing would take what the
            // emitter writes: the head goes out as a stream's would, and
            // the stream is settled without its body.
            $response->abandon();
            $this->write($this->serializeHead($response, null, $head->method === 'HEAD' && !$close, $close));
            $this->closing = $this->closing || $close;

            return;
        }

        $this->stream($response, $close);
    }

    private function respondBuffered(ResponseInterface $response, ParsedHead $head): void
    {
        $status = $response->getStatusCode();
        $close = $this->closesAfter($response, $head);
        $bodiless = $status < 200 || $status === 204 || $status === 304;
        $body = match (true) {
            $bodiless => '',
            $response instanceof BufferedResponse => $response->contents(),
            default => (string) $response->getBody(),
        };

        if ($bodiless) {
            $length = $status === 304 && $response->hasHeader('Content-Length') ? (int) $response->getHeaderLine('Content-Length') : null;
        } elseif ($head->method === 'HEAD') {
            // The length the GET body has, declared over a body a handler
            // may leave empty.
            $length = $response->hasHeader('Content-Length') ? (int) $response->getHeaderLine('Content-Length') : \strlen($body);
            $body = '';
        } else {
            $length = \strlen($body);
        }

        $this->write($this->serializeHead($response, $length, false, $close) . $body);
        $this->closing = $this->closing || $close;
    }

    /**
     * Sends the head, then runs the emitter on this Fiber, writing into
     * this connection. A body that ends is ended; one whose emitter
     * fails closes the connection without the last chunk, so the client
     * sees a truncated body rather than a complete one.
     */
    private function stream(ResponseInterface&StreamableResponseInterface $response, bool $close): void
    {
        $chunked = !$close;

        try {
            $this->write($this->serializeHead($response, null, $chunked, $close));
            ($response->getEmitter())(new StreamWriter($this, $chunked));

            if ($chunked) {
                $this->write("0\r\n\r\n");
            }

            $this->closing = $this->closing || $close;
        } catch (ClientGoneException) {
            (new ErrorLogLogger())->info('Client left during a streamed response.');
            $this->close();
        } catch (Throwable $e) {
            error_log(sprintf(
                'Streamed response emitter failed after the status and headers were sent; the connection is closed: %s: %s in %s:%d',
                $e::class,
                $e->getMessage(),
                $e->getFile(),
                $e->getLine(),
            ));
            $this->close();
        } finally {
            // Releases nothing once the emitter has run.
            $response->abandon();
        }
    }

    private function closesAfter(ResponseInterface $response, ParsedHead $head): bool
    {
        if (!$head->keepAlive || $this->closing || $this->server->stopping) {
            return true;
        }

        if ($response instanceof BufferedResponse && !$response->carries('connection')) {
            return false;
        }

        foreach ($response->getHeader('Connection') as $value) {
            foreach (explode(',', $value) as $option) {
                if (strcasecmp(trim($option), 'close') === 0) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The status line and header section of $response. The connection
     * framing headers are this server's: the application's
     * `Content-Length`, `Transfer-Encoding` and `Connection` are replaced
     * by the ones that describe what is sent. A {@see BufferedResponse}
     * hands over the lines it rendered as its headers were set.
     */
    private function serializeHead(ResponseInterface $response, ?int $length, bool $chunked, bool $close): string
    {
        $wire = $this->server->statusLine($response->getStatusCode(), $response->getReasonPhrase());

        if ($response instanceof BufferedResponse) {
            $wire .= $response->headerLines(self::FRAMING);
            $dated = $response->carries('date');
        } else {
            $dated = false;

            foreach ($response->getHeaders() as $name => $values) {
                $name = (string) $name;
                $lower = strtolower($name);

                if ($name === '' || isset(self::FRAMING[$lower])) {
                    continue;
                }

                $dated = $dated || $lower === 'date';

                foreach ($values as $value) {
                    $wire .= "{$name}: {$value}\r\n";
                }
            }
        }

        if (!$dated) {
            $wire .= $this->server->dateLine;
        }

        if ($length !== null) {
            $wire .= "Content-Length: {$length}\r\n";
        }

        if ($chunked) {
            $wire .= "Transfer-Encoding: chunked\r\n";
        }

        return $wire . ($close ? "Connection: close\r\n\r\n" : "Connection: keep-alive\r\n\r\n");
    }

    /**
     * Answers a request whose framing or size this server refuses, then
     * closes: the refusal is written, the sending side is shut, and what
     * the client still sends is read and dropped for a moment, so the
     * client reads the refusal rather than a reset.
     */
    private function refuse(int $status): void
    {
        $message = $status === 413
            ? BodyTooLargeException::exceeds($this->server->maxBodyBytes)->getMessage()
            : (new Response($status))->getReasonPhrase();
        $response = ErrorResponse::create($status, $message);
        $body = (string) $response->getBody();

        $this->lingering = true;
        $this->buffer = '';
        $this->head = null;
        $this->chunked = null;
        $this->write($this->serializeHead($response, \strlen($body), false, true) . $body);
    }

    private function write(string $bytes): void
    {
        if ($this->closed) {
            return;
        }

        $this->outbox .= $bytes;

        if ($this->writable === null) {
            $this->flush();
        }
    }

    private function flush(): void
    {
        if ($this->closed) {
            return;
        }

        $written = @fwrite($this->stream, $this->outbox);

        if ($written === false) {
            $this->close();

            return;
        }

        $this->outbox = (string) substr($this->outbox, $written);

        if ($this->outbox !== '') {
            $this->writable ??= EventLoop::onWritable($this->stream, $this->onWritable(...));

            if ($written > 0 || $this->stall === null) {
                $this->wroteAt = microtime(true);
            }

            $this->stall ??= EventLoop::unreference(EventLoop::delay($this->server->writeTimeout, $this->stalled(...)));

            return;
        }

        if ($this->writable !== null) {
            EventLoop::cancel($this->writable);
            $this->writable = null;
        }

        if ($this->stall !== null) {
            EventLoop::cancel($this->stall);
            $this->stall = null;
        }

        if ($this->lingering && $this->state !== self::LINGER) {
            $this->state = self::LINGER;
            $this->since = microtime(true);
            @stream_socket_shutdown($this->stream, \STREAM_SHUT_WR);
        } elseif ($this->closing && !$this->busy) {
            $this->close();
        }
    }

    /**
     * The stall timer's callback: closes the connection, as a client
     * leaving does, once its queued output has gone the write timeout
     * without progress; otherwise waits out the rest of it from the last
     * progress.
     */
    private function stalled(): void
    {
        $this->stall = null;
        $idle = microtime(true) - $this->wroteAt;

        if ($idle < $this->server->writeTimeout) {
            $this->stall = EventLoop::unreference(EventLoop::delay($this->server->writeTimeout - $idle, $this->stalled(...)));

            return;
        }

        $this->close();
    }

    /**
     * @return array{?string, ?int}
     */
    private static function address(string|false $name): array
    {
        if ($name === false || $name === '') {
            return [null, null];
        }

        $colon = strrpos($name, ':');

        if ($colon === false) {
            return [$name, null];
        }

        return [trim(substr($name, 0, $colon), '[]'), (int) substr($name, $colon + 1)];
    }
}
