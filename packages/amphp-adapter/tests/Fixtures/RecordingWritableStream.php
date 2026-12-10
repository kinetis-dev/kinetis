<?php

declare(strict_types=1);

namespace Kinetis\AmphpAdapter\Tests\Fixtures;

use Amp\ByteStream\ClosedException;
use Amp\ByteStream\StreamException;
use Amp\ByteStream\WritableStream;
use Amp\DeferredFuture;
use Closure;

use function Amp\delay;

/**
 * A connection's writable side that records each write it completes,
 * one entry per `send()` a socket would make. A $latency suspends every
 * write the way a peer that reads slowly does, and a close during that
 * wait fails the write, as closing a socket drops what it has not sent.
 */
final class RecordingWritableStream implements WritableStream
{
    /** @var list<array{float, string}> the time and bytes of each completed write */
    public array $writes = [];

    public bool $ended = false;

    private bool $closed = false;

    private readonly DeferredFuture $onClose;

    /**
     * @param ?Closure(string): void $onWrite called as each write completes
     */
    public function __construct(
        private readonly float $latency = 0.0,
        private readonly ?StreamException $failure = null,
        private readonly ?Closure $onWrite = null,
    ) {
        $this->onClose = new DeferredFuture();
    }

    /** Every completed write, joined. */
    public function bytes(): string
    {
        return implode('', array_column($this->writes, 1));
    }

    #[\Override]
    public function write(string $bytes): void
    {
        if (!$this->isWritable()) {
            throw new ClosedException('The stream is not writable');
        }

        if ($this->failure !== null) {
            throw $this->failure;
        }

        if ($this->latency > 0) {
            delay($this->latency);

            if ($this->closed) {
                throw new ClosedException('The socket was closed before writing completed');
            }
        }

        $this->writes[] = [microtime(true), $bytes];

        if ($this->onWrite !== null) {
            ($this->onWrite)($bytes);
        }
    }

    #[\Override]
    public function end(): void
    {
        $this->ended = true;
    }

    #[\Override]
    public function isWritable(): bool
    {
        return !$this->ended && !$this->closed;
    }

    #[\Override]
    public function close(): void
    {
        $this->closed = true;

        if (!$this->onClose->isComplete()) {
            $this->onClose->complete();
        }
    }

    #[\Override]
    public function isClosed(): bool
    {
        return $this->closed;
    }

    #[\Override]
    public function onClose(Closure $onClose): void
    {
        $this->onClose->getFuture()->finally($onClose);
    }
}
