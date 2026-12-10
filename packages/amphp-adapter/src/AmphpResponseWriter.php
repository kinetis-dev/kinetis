<?php

declare(strict_types=1);

namespace Kinetis\AmphpAdapter;

use Amp\ByteStream\ClosedException;
use Amp\ByteStream\WritableStream;
use Amp\Pipeline\DisposedException;
use Kinetis\Runtime\Exception\ClientGoneException;
use Kinetis\Runtime\ResponseWriter;

/**
 * Writes a streamed body into the sink of the pipe whose source amphp is
 * sending. A write suspends the writing Fiber once the pipe holds more
 * than its buffer, until the connection has taken enough of it.
 *
 * The adapter closes the pipe's source when the client leaves, which
 * fails a write waiting on the pipe ({@see DisposedException}) and
 * every later one ({@see ClosedException}): both are the client's
 * departure.
 *
 * @internal
 */
final readonly class AmphpResponseWriter implements ResponseWriter
{
    public function __construct(
        private WritableStream $sink,
    ) {}

    #[\Override]
    public function write(string $bytes): void
    {
        if ($bytes === '') {
            return;
        }

        try {
            $this->sink->write($bytes);
            // WritableStream::write() declares only ClosedException; a
            // write waiting on the pipe fails with the source's
            // DisposedException when the source is closed.
            // @phpstan-ignore catch.neverThrown
        } catch (ClosedException|DisposedException $e) {
            throw new ClientGoneException($e);
        }
    }
}
