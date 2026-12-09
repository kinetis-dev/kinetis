<?php

declare(strict_types=1);

namespace Kinetis\AmphpAdapter;

use Amp\ByteStream\ReadableStream;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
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
 * @internal
 */
final class RequestBodyStream implements StreamInterface
{
    private string $buffer = '';

    private bool $ended = false;

    private bool $detached = false;

    public function __construct(
        private readonly ReadableStream $source,
    ) {}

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
            $this->source->close();
        }

        return null;
    }

    #[\Override]
    public function getSize(): ?int
    {
        return null;
    }

    #[\Override]
    public function tell(): int
    {
        throw new RuntimeException('A request body stream has no position.');
    }

    #[\Override]
    public function eof(): bool
    {
        return $this->detached || $this->isFullyRead();
    }

    #[\Override]
    public function isSeekable(): bool
    {
        return false;
    }

    #[\Override]
    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        throw new RuntimeException('A request body stream is not seekable.');
    }

    #[\Override]
    public function rewind(): void
    {
        throw new RuntimeException('A request body stream is not seekable.');
    }

    #[\Override]
    public function isWritable(): bool
    {
        return false;
    }

    #[\Override]
    public function write(string $string): int
    {
        throw new RuntimeException('A request body stream is not writable.');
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
            throw new RuntimeException('The request body stream is detached.');
        }

        if ($length < 1) {
            return '';
        }

        while ($this->buffer === '' && !$this->ended) {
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
