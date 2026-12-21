<?php

declare(strict_types=1);

namespace Kinetis\HttpServer;

/**
 * How far {@see RequestParser::body()} has decoded one chunked body: the
 * offset in the buffer of the next chunk-size line, and the data of every
 * chunk before it. A caller that keeps it across reads of the same
 * buffer has each byte parsed once, whatever the chunk sizes. It may also
 * drop the bytes from the head's end up to `position` and move
 * `position` back to the head's end: they are already decoded.
 *
 * @internal
 */
final class ChunkedBody
{
    public string $decoded = '';

    public function __construct(
        public int $position,
    ) {}
}
