<?php

declare(strict_types=1);

namespace Kinetis\AmphpAdapter;

use Amp\ByteStream\ReadableStream;
use Amp\ByteStream\WritableStream;
use Amp\Http\Server\Driver\Client;
use Amp\Http\Server\Driver\HttpDriver;

/**
 * One connection's driver, handed a {@see CoalescingWritableStream} over
 * the connection's writable side and a {@see CoalescingClient} whose
 * close waits for it. A stop waits for that stream's queued bytes as
 * well, which the driver's own stop no longer covers: its last write
 * returns once the bytes are buffered.
 *
 * @internal
 */
final class CoalescingHttpDriver implements HttpDriver
{
    private ?CoalescingWritableStream $stream = null;

    public function __construct(
        private readonly HttpDriver $driver,
    ) {}

    #[\Override]
    public function getApplicationLayerProtocols(): array
    {
        return $this->driver->getApplicationLayerProtocols();
    }

    #[\Override]
    public function handleClient(Client $client, ReadableStream $readableStream, WritableStream $writableStream): void
    {
        $this->stream = $stream = new CoalescingWritableStream($writableStream);
        $this->driver->handleClient(new CoalescingClient($client, $stream), $readableStream, $stream);
    }

    #[\Override]
    public function getPendingRequestCount(): int
    {
        return $this->driver->getPendingRequestCount();
    }

    #[\Override]
    public function stop(): void
    {
        $this->driver->stop();
        $this->stream?->awaitFlushed();
    }
}
