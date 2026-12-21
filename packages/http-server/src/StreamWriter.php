<?php

declare(strict_types=1);

namespace Kinetis\HttpServer;

use Kinetis\Runtime\ResponseWriter;

/**
 * Writes a streamed body into its connection: as one chunk per write on
 * a kept-alive connection, as the bytes themselves on one that closes
 * when the body ends. A write suspends the emitter while the client has
 * more than {@see Connection::OUTBOX_BYTES} left to take, and fails with
 * `ClientGoneException` once the connection is closed.
 *
 * @internal
 */
final readonly class StreamWriter implements ResponseWriter
{
    public function __construct(
        private Connection $connection,
        private bool $chunked,
    ) {}

    #[\Override]
    public function write(string $bytes): void
    {
        if ($bytes === '') {
            return;
        }

        $this->connection->send($bytes, $this->chunked);
    }
}
