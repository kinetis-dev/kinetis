<?php

declare(strict_types=1);

namespace Kinetis\AmphpAdapter;

use Amp\ByteStream\ReadableStream;
use Kinetis\Http\Exception\StreamException;
use Psr\Http\Message\StreamInterface;
use Throwable;

/**
 * An amphp request body as a PSR-7 stream that is read as the client
 * sends it. `read()` suspends the calling Fiber until the next bytes
 * arrive, so a body is never buffered here: `RequestBodyMiddleware`
 * stages and bounds it, which keeps the body limit in one place.
 *
 * Read-only, not seekable, and readable once, like `php://input` under a
 * SAPI that does not buffer it.
 *
 * Without a source the request declared no body (no `Transfer-Encoding`,
 * no positive `Content-Length`), which HTTP/1.1 framing makes an empty
 * one: the stream is then fully read from the start, its size is 0 and
 * it seeks like any empty stream, so `RequestBodyMiddleware` hands it on
 * as it is and nothing reads or waits on amphp's body.
 *
 * @internal
 */
final class RequestBodyStream implements StreamInterface
{
    private string $buffer = '';

    private bool $ended;

    private bool $detached = false;

    public function __construct(
        private readonly ?ReadableStream $source,
    ) {
        $this->ended = $source === null;
    }

    /**
     * Whether every byte the client sent has been read. An adapter that
     * answers before the body was read closes the connection, so the
     * unread bytes are never taken for the next request.
     */
    public function isFullyRead(): bool
    {
        return $this->ended && $this->buffer === '';
    }

    #[\Override]
    public function __toString(): string
    {
        try {
            return $this->getContents();
        } catch (Throwable) {
            return '';
        }
    }

    #[\Override]
    public function close(): void
    {
        $this->detach();
    }

    #[\Override]
    public function detach()
    {
        if (!$this->detached) {
            $this->detached = true;
            $this->buffer = '';
            $this->source?->close();
        }

        return null;
    }

    #[\Override]
    public function getSize(): ?int
    {
        return $this->source === null ? 0 : null;
    }

    #[\Override]
    public function tell(): int
    {
        return $this->source === null ? 0 : throw new StreamException('A request body stream has no position.');
    }

    #[\Override]
    public function eof(): bool
    {
        return $this->detached || $this->isFullyRead();
    }

    #[\Override]
    public function isSeekable(): bool
    {
        return $this->source === null && !$this->detached;
    }

    /**
     * Only an empty stream seeks, and only to its one position, 0.
     */
    #[\Override]
    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        if (!$this->isSeekable()) {
            throw new StreamException('A request body stream is not seekable.');
        }

        if ($offset !== 0) {
            throw new StreamException('An empty request body has no position but 0.');
        }
    }

    #[\Override]
    public function rewind(): void
    {
        $this->seek(0);
    }

    #[\Override]
    public function isWritable(): bool
    {
        return false;
    }

    #[\Override]
    public function write(string $string): int
    {
        throw new StreamException('A request body stream is not writable.');
    }

    #[\Override]
    public function isReadable(): bool
    {
        return !$this->detached;
    }

    #[\Override]
    public function read(int $length): string
    {
        if ($this->detached) {
            throw new StreamException('The request body stream is detached.');
        }

        if ($length < 1) {
            return '';
        }

        while ($this->buffer === '' && !$this->ended && $this->source !== null) {
            $chunk = $this->source->read();

            if ($chunk === null) {
                $this->ended = true;
            } else {
                $this->buffer = $chunk;
            }
        }

        $read = substr($this->buffer, 0, $length);
        $this->buffer = substr($this->buffer, strlen($read));

        return $read;
    }

    #[\Override]
    public function getContents(): string
    {
        $contents = '';

        while (!$this->eof()) {
            $contents .= $this->read(65_536);
        }

        return $contents;
    }

    #[\Override]
    public function getMetadata(?string $key = null): mixed
    {
        return $key === null ? [] : null;
    }
}
