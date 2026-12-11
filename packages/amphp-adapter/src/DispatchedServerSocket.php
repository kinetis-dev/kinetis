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
use LogicException;
use Revolt\EventLoop;
use Revolt\EventLoop\Suspension;
use Socket;

/**
 * A server process's side of the {@see Supervisor}'s dispatch: the
 * connections it accepts are the ones the supervisor accepted on the
 * listening socket and handed to it over its channel, a Unix socket
 * pair.
 *
 * {@see accept()} writes one {@see WANT} byte and waits; the supervisor
 * answers with one connection, sent as a descriptor (`SCM_RIGHTS`)
 * riding one {@see CONNECTION} byte. When a connection it returned
 * closes, for whatever reason, it writes one {@see CLOSED} byte. The
 * supervisor counts those to send each connection to the waiting process
 * that holds the fewest. amphp's connection limiter wraps this socket,
 * so a process holding `APP_MAX_CONNECTIONS` connections does not call
 * {@see accept()} and is sent none.
 *
 * One want is outstanding at a time: an accept cancelled after its want
 * leaves the want standing, and the connection that answers it is
 * returned by the next {@see accept()}. {@see close()}, or the
 * supervisor closing its end, resolves a pending accept with null and
 * closes the channel.
 *
 * Writes to the channel never block: a byte the channel cannot take yet
 * waits in a buffer until the channel is writable.
 *
 * @internal
 */
final class DispatchedServerSocket implements ServerSocket
{
    /** The process serves; written once, by {@see Supervisor}. */
    public const string READY = 'r';

    /** The process waits in accept() for one connection. */
    public const string WANT = 'w';

    /** A connection the process was handed has closed. */
    public const string CLOSED = 'c';

    /** The byte a handed connection's descriptor rides on. */
    public const string CONNECTION = 'f';

    /** @var resource|null */
    private $channel;

    private ?Socket $socket;

    private readonly string $readable;

    private ?string $writable = null;

    private string $outbox = '';

    private bool $wanting = false;

    /** @var Suspension<bool>|null */
    private ?Suspension $acceptor = null;

    /** @var Closure(CancelledException): void */
    private readonly Closure $cancel;

    private readonly DeferredFuture $onClose;

    /**
     * @param resource $channel this process's end of its channel
     * @param positive-int $chunkSize
     */
    public function __construct(
        $channel,
        private readonly SocketAddress $address,
        private readonly BindContext $bindContext,
        private readonly int $chunkSize = ResourceSocket::DEFAULT_CHUNK_SIZE,
    ) {
        $socket = socket_import_stream($channel);

        if ($socket === false) {
            throw new LogicException('The dispatch channel is not a socket.');
        }

        stream_set_blocking($channel, false);
        $this->channel = $channel;
        $this->socket = $socket;
        $this->onClose = new DeferredFuture();

        $acceptor = &$this->acceptor;
        $this->readable = EventLoop::disable(EventLoop::onReadable($channel, static function () use (&$acceptor): void {
            $acceptor?->resume(true);
            $acceptor = null;
        }));

        $readable = $this->readable;
        $this->cancel = static function (CancelledException $exception) use (&$acceptor, $readable): void {
            EventLoop::disable($readable);
            $acceptor?->throw($exception);
            $acceptor = null;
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
        if ($this->acceptor !== null) {
            throw new PendingAcceptError();
        }

        if ($this->channel === null) {
            return null;
        }

        if (!$this->wanting) {
            $this->wanting = true;
            $this->send(self::WANT);
        }

        EventLoop::enable($this->readable);
        $id = $cancellation?->subscribe($this->cancel);

        try {
            do {
                $this->acceptor = EventLoop::getSuspension();

                if (!$this->acceptor->suspend()) {
                    return null;
                }

                $stream = $this->receive();
            } while ($stream === null && $this->channel !== null);
        } finally {
            if ($this->channel !== null) {
                EventLoop::disable($this->readable);
            }

            /** @psalm-suppress PossiblyNullArgument $id is set whenever $cancellation is */
            $cancellation?->unsubscribe($id);
        }

        if ($stream === null) {
            return null;
        }

        $this->wanting = false;
        $connection = ResourceSocket::fromServerSocket($stream, $this->chunkSize);
        // Fires once, on whichever side ends the connection.
        $connection->onClose(fn () => $this->send(self::CLOSED));

        return $connection;
    }

    #[\Override]
    public function close(): void
    {
        if ($this->channel === null) {
            return;
        }

        EventLoop::cancel($this->readable);

        if ($this->writable !== null) {
            EventLoop::cancel($this->writable);
        }

        // An imported socket keeps its stream open until it is released.
        $this->socket = null;
        fclose($this->channel);
        $this->channel = null;

        $this->acceptor?->resume(false);
        $this->acceptor = null;
        $this->onClose->complete();
    }

    #[\Override]
    public function isClosed(): bool
    {
        return $this->channel === null;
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

    /**
     * The connection the supervisor sent, or null while none has arrived.
     * The supervisor closing its end closes this socket.
     *
     * @return resource|null
     */
    private function receive()
    {
        if ($this->socket === null) {
            return null;
        }

        $message = ['buffer_size' => 1, 'controllen' => socket_cmsg_space(\SOL_SOCKET, \SCM_RIGHTS, 1)];
        $received = @socket_recvmsg($this->socket, $message);

        if ($received === false && socket_last_error($this->socket) === \SOCKET_EAGAIN) {
            socket_clear_error($this->socket);

            return null;
        }

        if (!$received) {
            $this->close();

            return null;
        }

        $descriptor = $message['control'][0]['data'][0] ?? null;
        $stream = $descriptor instanceof Socket ? socket_export_stream($descriptor) : false;

        if ($stream === false) {
            // The connection was sent but not installed here (this
            // process is out of descriptors, say): it is gone, so it is
            // reported closed, and this accept wants another.
            $this->send(self::CLOSED . self::WANT);

            return null;
        }

        return $stream;
    }

    private function send(string $byte): void
    {
        if ($this->channel === null) {
            return;
        }

        $this->outbox .= $byte;

        if ($this->writable === null) {
            $this->flush();
        }
    }

    private function flush(): void
    {
        if ($this->channel === null) {
            return;
        }

        $written = @fwrite($this->channel, $this->outbox);

        if ($written === false) {
            // The supervisor is gone; nothing reads what is left.
            $this->outbox = '';
        } else {
            $this->outbox = substr($this->outbox, $written);
        }

        if ($this->outbox === '' && $this->writable !== null) {
            EventLoop::cancel($this->writable);
            $this->writable = null;
        } elseif ($this->outbox !== '' && $this->writable === null) {
            $this->writable = EventLoop::unreference(EventLoop::onWritable($this->channel, fn () => $this->flush()));
        }
    }
}
