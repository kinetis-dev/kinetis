<?php

declare(strict_types=1);

namespace Kinetis\AmphpAdapter;

use Amp\Socket\BindContext;
use Amp\Socket\ServerSocket;
use Amp\Socket\ServerSocketFactory;
use Amp\Socket\SocketAddress;
use LogicException;

/**
 * Hands amphp a {@see DispatchedServerSocket} over a server process's
 * channel to the {@see Supervisor}, instead of binding a socket. The
 * address amphp asks for names the server; the supervisor holds the
 * listening socket. It is handed out once, since one server owns the
 * channel.
 *
 * @internal
 */
final class DispatchedServerSocketFactory implements ServerSocketFactory
{
    /** @var resource|null */
    private $channel;

    /**
     * @param resource $channel this process's end of its channel
     */
    public function __construct($channel)
    {
        $this->channel = $channel;
    }

    #[\Override]
    public function listen(SocketAddress|string $address, ?BindContext $bindContext = null): ServerSocket
    {
        $channel = $this->channel ?? throw new LogicException('The dispatch channel was already handed out.');
        $this->channel = null;

        return new DispatchedServerSocket(
            $channel,
            $address instanceof SocketAddress ? $address : SocketAddress\fromString($address),
            $bindContext ?? new BindContext(),
        );
    }
}
