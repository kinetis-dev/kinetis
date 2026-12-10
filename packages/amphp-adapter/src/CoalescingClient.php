<?php

declare(strict_types=1);

namespace Kinetis\AmphpAdapter;

use Amp\Http\Server\Driver\Client;
use Amp\Socket\SocketAddress;
use Amp\Socket\TlsInfo;
use Closure;

/**
 * The connection as amphp's driver sees it once its writes are
 * coalesced: closing it waits for the bytes the driver already wrote
 * ({@see CoalescingWritableStream::closeAfterFlush()}). The driver
 * closes the connection right after its last response when the server
 * stops or the client half-closed, and that response may still be
 * queued. Everything else is the wrapped client's.
 *
 * @internal
 */
final readonly class CoalescingClient implements Client
{
    public function __construct(
        private Client $client,
        private CoalescingWritableStream $stream,
    ) {}

    #[\Override]
    public function getId(): int
    {
        return $this->client->getId();
    }

    #[\Override]
    public function getRemoteAddress(): SocketAddress
    {
        return $this->client->getRemoteAddress();
    }

    #[\Override]
    public function getLocalAddress(): SocketAddress
    {
        return $this->client->getLocalAddress();
    }

    #[\Override]
    public function getTlsInfo(): ?TlsInfo
    {
        return $this->client->getTlsInfo();
    }

    #[\Override]
    public function close(): void
    {
        $this->stream->closeAfterFlush($this->client->close(...));
    }

    #[\Override]
    public function isClosed(): bool
    {
        return $this->client->isClosed();
    }

    #[\Override]
    public function onClose(Closure $onClose): void
    {
        $this->client->onClose($onClose);
    }
}
