<?php

declare(strict_types=1);

namespace Kinetis\AmphpAdapter\Tests\Fixtures;

use Amp\Http\Server\Driver\Client;
use Amp\Socket\InternetAddress;
use Amp\Socket\SocketAddress;
use Amp\Socket\TlsInfo;
use Closure;

/** An amphp client connection that exists only in memory. */
final class FakeClient implements Client
{
    private bool $closed = false;

    public function __construct(
        private readonly string $remoteAddress = '127.0.0.1',
        private readonly int $remotePort = 40_000,
    ) {}

    #[\Override]
    public function getId(): int
    {
        return spl_object_id($this);
    }

    #[\Override]
    public function getRemoteAddress(): SocketAddress
    {
        return new InternetAddress($this->remoteAddress, $this->remotePort);
    }

    #[\Override]
    public function getLocalAddress(): SocketAddress
    {
        return new InternetAddress('127.0.0.1', 8080);
    }

    #[\Override]
    public function getTlsInfo(): ?TlsInfo
    {
        return null;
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
