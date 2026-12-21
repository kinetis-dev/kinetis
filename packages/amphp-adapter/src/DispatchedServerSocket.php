<?php

declare(strict_types=1);

namespace Kinetis\AmphpAdapter;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\DeferredFuture;
use Amp\Socket\BindContext;
use Amp\Socket\PendingAcceptError;
use Amp\Socket\ResourceSocket;
use Amp\Socket\ServerSocket;
use Amp\Socket\SocketAddress;
use Closure;
use Kinetis\ProcessSupervisor\DispatchChannel;
use Kinetis\ProcessSupervisor\Supervisor;

/**
 * amphp's server socket over a server process's {@see DispatchChannel}
 * to the {@see Supervisor}: the connections it accepts are the ones the
 * supervisor accepted on the listening socket and handed to this
 * process.
 *
 * Each connection {@see accept()} returns is reported to the supervisor
 * when it closes, for whatever reason. amphp's connection limiter wraps
 * this socket, so a process holding `APP_MAX_CONNECTIONS` connections
 * does not call {@see accept()} and is sent none.
 *
 * A cancelled accept leaves its want standing, and the connection that
 * answers it is returned by the next {@see accept()}. {@see close()}, or
 * the supervisor closing its end, resolves a pending accept with null
 * and closes the channel.
 *
 * @internal
 */
final class DispatchedServerSocket implements ServerSocket
{
    /** @var Closure(CancelledException): void */
    private readonly Closure $cancel;

    /** @var DeferredFuture<null> */
    private readonly DeferredFuture $onClose;

    /**
     * @param positive-int $chunkSize
     */
    public function __construct(
        private readonly DispatchChannel $channel,
        private readonly SocketAddress $address,
        private readonly BindContext $bindContext,
        private readonly int $chunkSize = ResourceSocket::DEFAULT_CHUNK_SIZE,
    ) {
        $this->onClose = new DeferredFuture();
        $this->cancel = static function (CancelledException $exception) use ($channel): void {
            $channel->abortAccept($exception);
        };
    }

    public function __destruct()
    {
        $this->close();
    }

    /**
     * @throws PendingAcceptError when another accept is pending
     */
    #[\Override]
    public function accept(?Cancellation $cancellation = null): ?ResourceSocket
    {
        if ($this->channel->isAccepting()) {
            throw new PendingAcceptError();
        }

        if ($this->channel->isClosed()) {
            return null;
        }

        $id = $cancellation?->subscribe($this->cancel);

        try {
            $stream = $this->channel->accept();
        } finally {
            if ($id !== null) {
                $cancellation->unsubscribe($id);
            }
        }

        if ($stream === null) {
            // The channel closed, from either end.
            $this->close();

            return null;
        }

        $connection = ResourceSocket::fromServerSocket($stream, $this->chunkSize);
        // Fires once, on whichever side ends the connection, and keeps
        // this socket alive until then.
        $connection->onClose(fn () => $this->channel->closed());

        return $connection;
    }

    #[\Override]
    public function close(): void
    {
        $this->channel->close();

        if (!$this->onClose->isComplete()) {
            $this->onClose->complete();
        }
    }

    #[\Override]
    public function isClosed(): bool
    {
        return $this->channel->isClosed();
    }

    #[\Override]
    public function onClose(Closure $onClose): void
    {
        $this->onClose->getFuture()->finally($onClose);
    }

    #[\Override]
    public function getAddress(): SocketAddress
    {
        return $this->address;
    }

    #[\Override]
    public function getBindContext(): BindContext
    {
        return $this->bindContext;
    }
}
