<?php

declare(strict_types=1);

namespace Kinetis\Http;

use InvalidArgumentException;
use Kinetis\Http\Exception\StreamException;
use Psr\Http\Message\StreamInterface;

/**
 * A readable, writable, seekable PSR-7 stream held in a PHP string, with
 * no resource behind it: nothing to open, and nothing to close when the
 * message it belongs to is released.
 *
 * It reads, writes, and casts the way a `php://memory` stream does: a
 * write overwrites from the cursor and extends past the end, and a string
 * cast answers the whole contents and leaves the cursor at the end. Once
 * detached or closed it holds nothing and every operation that needs the
 * contents throws.
 *
 * @internal
 */
final class StringStream implements StreamInterface
{
    private int $position = 0;

    private bool $detached = false;

    public function __construct(
        private string $contents = '',
    ) {}

    #[\Override]
    public function __toString(): string
    {
        if ($this->detached) {
            return '';
        }

        $this->position = \strlen($this->contents);

        return $this->contents;
    }

    #[\Override]
    public function close(): void
    {
        $this->detach();
    }

    #[\Override]
    public function detach()
    {
        $this->contents = '';
        $this->position = 0;
        $this->detached = true;

        return null;
    }

    #[\Override]
    public function getSize(): ?int
    {
        return $this->detached ? null : \strlen($this->contents);
    }

    #[\Override]
    public function tell(): int
    {
        $this->assertAttached();

        return $this->position;
    }

    #[\Override]
    public function eof(): bool
    {
        return $this->detached || $this->position >= \strlen($this->contents);
    }

    #[\Override]
    public function isSeekable(): bool
    {
        return !$this->detached;
    }

    #[\Override]
    public function seek(int $offset, int $whence = \SEEK_SET): void
    {
        $this->assertAttached();

        $target = match ($whence) {
            \SEEK_SET => $offset,
            \SEEK_CUR => $this->position + $offset,
            \SEEK_END => \strlen($this->contents) + $offset,
            default => throw new InvalidArgumentException("Invalid whence value {$whence}."),
        };

        if ($target < 0 || $target > \strlen($this->contents)) {
            throw new StreamException("Unable to seek to stream position {$target}.");
        }

        $this->position = $target;
    }

    #[\Override]
    public function rewind(): void
    {
        $this->seek(0);
    }

    #[\Override]
    public function isWritable(): bool
    {
        return !$this->detached;
    }

    #[\Override]
    public function write(string $string): int
    {
        $this->assertAttached();

        $length = \strlen($string);
        $this->contents = \substr_replace($this->contents, $string, $this->position, $length);
        $this->position += $length;

        return $length;
    }

    #[\Override]
    public function isReadable(): bool
    {
        return !$this->detached;
    }

    #[\Override]
    public function read(int $length): string
    {
        $this->assertAttached();

        if ($length < 0) {
            throw new StreamException('Length parameter cannot be negative.');
        }

        $chunk = \substr($this->contents, $this->position, $length);
        $this->position += \strlen($chunk);

        return $chunk;
    }

    #[\Override]
    public function getContents(): string
    {
        $this->assertAttached();

        $rest = \substr($this->contents, $this->position);
        $this->position = \strlen($this->contents);

        return $rest;
    }

    /**
     * @return ($key is null ? array{} : null)
     */
    #[\Override]
    public function getMetadata(?string $key = null)
    {
        return $key === null ? [] : null;
    }

    private function assertAttached(): void
    {
        if ($this->detached) {
            throw new StreamException('Stream is detached.');
        }
    }
}
