<?php

declare(strict_types=1);

namespace Kinetis\AmphpAdapter\Tests\Fixtures;

use Amp\ByteStream\ReadableStream;
use Amp\ByteStream\ReadableStreamIteratorAggregate;
use Amp\Cancellation;
use Closure;

/**
 * A response body whose chunks are all ready: each read returns the
 * next one without suspending, the way a body already in memory or a
 * fast producer does. $onRead sees each chunk as it is handed out.
 *
 * @implements \IteratorAggregate<int, string>
 */
final class ReadyChunks implements ReadableStream, \IteratorAggregate
{
    use ReadableStreamIteratorAggregate;

    private bool $closed = false;

    /**
     * @param list<string> $chunks
     * @param ?Closure(string): void $onRead
     */
    public function __construct(
        private array $chunks,
        private readonly ?Closure $onRead = null,
    ) {}

    #[\Override]
    public function read(?Cancellation $cancellation = null): ?string
    {
        $chunk = array_shift($this->chunks);

        if ($chunk !== null && $this->onRead !== null) {
            ($this->onRead)($chunk);
        }

        return $chunk;
    }

    #[\Override]
    public function isReadable(): bool
    {
        return !$this->closed && $this->chunks !== [];
    }

    #[\Override]
    public function close(): void
    {
        $this->closed = true;
    }

    #[\Override]
    public function isClosed(): bool
    {
        return $this->closed;
    }

    #[\Override]
    public function onClose(Closure $onClose): void {}
}
