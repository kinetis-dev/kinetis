<?php

declare(strict_types=1);

namespace Kinetis\AmphpAdapter;

use Amp\ByteStream\ClosedException;
use Amp\ByteStream\StreamException;
use Amp\ByteStream\WritableStream;
use Amp\DeferredFuture;
use Amp\Http\Server\Driver\HttpDriver;
use Closure;
use Revolt\EventLoop;

/**
 * A connection's writable side that sends what one Fiber writes in a
 * row as one write. amphp's HTTP/1.1 driver writes a response's header
 * block, each body chunk and the chunked terminator separately, and
 * every write to the socket is its own `send()`.
 *
 * {@see write()} appends to a buffer and queues one flush as a
 * microtask. The flush runs once the writing Fiber suspends or returns,
 * and before anything its write led to runs: the driver's next read,
 * its close of the connection, or the next response. A body chunk that
 * is not ready yet suspends the writer, so the bytes written before it
 * are sent without waiting for it.
 *
 * Backpressure: once the buffer reaches {@see FLUSH_THRESHOLD}, the
 * writer writes it itself and waits until the connection takes it. A
 * queued flush the connection cannot take at once finishes on the
 * event loop, and the next {@see write()} or {@see end()} waits for it,
 * so at most one flush runs apart from its writer and no more than the
 * threshold plus one chunk waits in memory.
 *
 * Failures: a write the writer makes itself throws as the wrapped
 * stream's write does. A queued flush that fails closes the wrapped
 * stream, which ends the driver's read of the connection, and the next
 * {@see write()} or {@see end()} throws that failure.
 *
 * Closing: {@see close()}, and {@see CoalescingClient::close()} for the
 * connection, close once the bytes already accepted are written, or
 * failed, or after {@see HttpDriver::DEFAULT_STREAM_TIMEOUT} seconds,
 * whichever is first, so a close the driver makes right after a
 * response does not drop that response. Nothing more is accepted from
 * the moment a close is requested. A driver's stop waits for the
 * accepted bytes the same way ({@see awaitFlushed()}), bounded by the
 * caller's own timeout.
 *
 * The wrapped stream must queue each write in call order, as amphp's
 * resource streams do, since a queued flush and a later write the
 * writer makes itself may both be waiting on it.
 *
 * @internal
 */
final class CoalescingWritableStream implements WritableStream
{
    /** The buffered bytes at which the writer writes them itself. */
    public const int FLUSH_THRESHOLD = 65_536;

    private string $buffer = '';

    /** Whether a flush microtask is queued. */
    private bool $queued = false;

    /** Whether a queued flush is waiting for the connection to take its bytes. */
    private bool $flushing = false;

    /**
     * Completed when a queued flush ends, for callers waiting on it.
     *
     * @var DeferredFuture<null>|null
     */
    private ?DeferredFuture $flushed = null;

    private ?StreamException $error = null;

    private bool $writable = true;

    /** @var list<Closure(): void> */
    private array $closers = [];

    private ?string $closeTimer = null;

    public function __construct(
        private readonly WritableStream $stream,
    ) {}

    #[\Override]
    public function write(string $bytes): void
    {
        $this->awaitQueuedFlush();

        if ($this->error !== null) {
            throw $this->error;
        }

        if (!$this->isWritable()) {
            throw new ClosedException('The stream is not writable');
        }

        if ($bytes === '') {
            return;
        }

        $this->buffer .= $bytes;

        if (\strlen($this->buffer) >= self::FLUSH_THRESHOLD) {
            $this->flushNow();

            return;
        }

        if (!$this->queued) {
            $this->queued = true;
            // Created per flush rather than stored: a stored closure
            // bound to $this would be a cycle only the collector frees.
            EventLoop::queue($this->flushInLoop(...));
        }
    }

    /**
     * Writes what is buffered, waiting for the connection to take it,
     * then ends the wrapped stream.
     */
    #[\Override]
    public function end(): void
    {
        $this->awaitQueuedFlush();

        if ($this->error !== null) {
            throw $this->error;
        }

        $this->writable = false;

        if ($this->buffer !== '') {
            $this->flushNow();
        }

        $this->stream->end();
    }

    #[\Override]
    public function isWritable(): bool
    {
        return $this->writable && $this->error === null && $this->stream->isWritable();
    }

    #[\Override]
    public function close(): void
    {
        $this->closeAfterFlush($this->stream->close(...));
    }

    #[\Override]
    public function isClosed(): bool
    {
        return $this->stream->isClosed();
    }

    #[\Override]
    public function onClose(Closure $onClose): void
    {
        $this->stream->onClose($onClose);
    }

    /**
     * Stops accepting writes and calls $close once the bytes already
     * accepted are written or failed, or after the driver's stream
     * timeout, whichever is first.
     *
     * @param Closure(): void $close
     */
    public function closeAfterFlush(Closure $close): void
    {
        $this->writable = false;

        if (!$this->queued && !$this->flushing) {
            $close();

            return;
        }

        $this->closers[] = $close;
        $this->closeTimer ??= EventLoop::unreference(
            EventLoop::delay(HttpDriver::DEFAULT_STREAM_TIMEOUT, $this->runClosers(...)),
        );
    }

    /**
     * Returns once no flush is queued or waiting for the connection, so
     * the bytes accepted so far are written or failed. Returns at once
     * when nothing is pending, a closed or failed stream included.
     */
    public function awaitFlushed(): void
    {
        while ($this->queued || $this->flushing) {
            ($this->flushed ??= new DeferredFuture())->getFuture()->await();
        }
    }

    private function flushInLoop(): void
    {
        $this->queued = false;

        try {
            if ($this->buffer !== '') {
                $bytes = $this->buffer;
                $this->buffer = '';
                $this->flushing = true;

                try {
                    $this->stream->write($bytes);
                } catch (StreamException $e) {
                    $this->fail($e);
                } finally {
                    $this->flushing = false;
                }
            }
        } finally {
            $flushed = $this->flushed;
            $this->flushed = null;
            $flushed?->complete();
        }

        if ($this->closers !== [] && !$this->queued) {
            $this->runClosers();
        }
    }

    /**
     * @throws StreamException
     */
    private function flushNow(): void
    {
        $bytes = $this->buffer;
        $this->buffer = '';

        try {
            $this->stream->write($bytes);
        } catch (StreamException $e) {
            $this->fail($e);

            throw $e;
        }
    }

    private function awaitQueuedFlush(): void
    {
        while ($this->flushing) {
            ($this->flushed ??= new DeferredFuture())->getFuture()->await();
        }
    }

    private function fail(StreamException $e): void
    {
        $this->error ??= $e;
        $this->buffer = '';
        $this->stream->close();
    }

    private function runClosers(): void
    {
        if ($this->closeTimer !== null) {
            EventLoop::cancel($this->closeTimer);
            $this->closeTimer = null;
        }

        $closers = $this->closers;
        $this->closers = [];

        foreach ($closers as $close) {
            $close();
        }
    }
}
