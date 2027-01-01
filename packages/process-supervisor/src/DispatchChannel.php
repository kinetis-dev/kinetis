<?php

declare(strict_types=1);

namespace Kinetis\ProcessSupervisor;

use Closure;
use LogicException;
use Revolt\EventLoop;
use Revolt\EventLoop\Suspension;
use Socket;
use Throwable;

/**
 * A server process's end of its channel to the {@see Supervisor}, a Unix
 * socket pair, on the Revolt event loop. A server adapter accepts its
 * connections through it instead of from a listening socket.
 *
 * {@see accept()} writes one {@see WANT} byte and waits; the supervisor
 * answers with one connection, sent as a descriptor (`SCM_RIGHTS`)
 * riding one {@see CONNECTION} byte. When a connection it returned
 * closes, for whatever reason, the adapter calls {@see closed()}, which
 * writes one {@see CLOSED} byte. The supervisor counts those to send
 * each connection to the waiting process that holds the fewest. An
 * adapter holding as many connections as it serves at once does not
 * call {@see accept()} and is sent none.
 *
 * One want is outstanding at a time: an accept ended by
 * {@see abortAccept()} after its want leaves the want standing, and the
 * connection that answers it is returned by the next {@see accept()}.
 * {@see close()}, or the supervisor closing its end, resolves a pending
 * accept with null and closes the channel. The supervisor's end closing,
 * which a pending accept sees, also calls `$peerGone`: the process has
 * no supervisor left to stop it, so its owner stops it.
 *
 * Writes to the channel never block: a byte the channel cannot take yet
 * waits in a buffer until the channel is writable.
 */
final class DispatchChannel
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

    /**
     * @param resource $channel this process's end of its channel
     * @param Closure(): void $peerGone called once when the supervisor's
     *     end of the channel is found closed
     */
    public function __construct(
        $channel,
        private readonly Closure $peerGone,
    ) {
        $socket = socket_import_stream($channel);

        if ($socket === false) {
            throw new LogicException('The dispatch channel is not a socket.');
        }

        stream_set_blocking($channel, false);
        $this->channel = $channel;
        $this->socket = $socket;

        $acceptor = &$this->acceptor;
        $this->readable = EventLoop::disable(EventLoop::onReadable($channel, static function () use (&$acceptor): void {
            $acceptor?->resume(true);
            $acceptor = null;
        }));
    }

    public function __destruct()
    {
        $this->close();
    }

    /**
     * Waits for the connection the supervisor sends this process, asking
     * for one first unless a want is already outstanding.
     *
     * @return resource|null the connection's stream, or null once the
     *     channel is closed
     *
     * @throws LogicException when another accept is pending
     */
    public function accept()
    {
        if ($this->acceptor !== null) {
            throw new LogicException('Another accept is pending on the dispatch channel.');
        }

        if ($this->channel === null) {
            return null;
        }

        if (!$this->wanting) {
            $this->wanting = true;
            $this->send(self::WANT);
        }

        EventLoop::enable($this->readable);

        try {
            do {
                /** @var Suspension<bool> $acceptor */
                $acceptor = EventLoop::getSuspension();
                $this->acceptor = $acceptor;

                if (!$acceptor->suspend()) {
                    return null;
                }

                $stream = $this->receive();
            } while ($stream === null && $this->channel !== null);
        } finally {
            if ($this->channel !== null) {
                EventLoop::disable($this->readable);
            }
        }

        if ($stream === null) {
            return null;
        }

        $this->wanting = false;

        return $stream;
    }

    public function isAccepting(): bool
    {
        return $this->acceptor !== null;
    }

    /**
     * Ends a pending {@see accept()} by throwing $reason from it. The want
     * stays outstanding.
     */
    public function abortAccept(Throwable $reason): void
    {
        EventLoop::disable($this->readable);
        $this->acceptor?->throw($reason);
        $this->acceptor = null;
    }

    /** Reports that a connection {@see accept()} returned has closed. */
    public function closed(): void
    {
        $this->send(self::CLOSED);
    }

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
    }

    public function isClosed(): bool
    {
        return $this->channel === null;
    }

    /**
     * The connection the supervisor sent, or null while none has arrived.
     * The supervisor closing its end closes this channel and calls
     * `$peerGone`.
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

        if ($received === false || $received === 0) {
            $this->close();
            ($this->peerGone)();

            return null;
        }

        /** @var array{control?: list<array{data?: list<mixed>}>} $message socket_recvmsg()'s answer */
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
