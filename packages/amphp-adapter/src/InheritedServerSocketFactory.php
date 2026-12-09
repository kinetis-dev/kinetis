<?php

declare(strict_types=1);

namespace Kinetis\AmphpAdapter;

use Amp\Socket\BindContext;
use Amp\Socket\ResourceServerSocket;
use Amp\Socket\ServerSocket;
use Amp\Socket\ServerSocketFactory;
use Amp\Socket\SocketAddress;
use LogicException;

/**
 * Hands amphp the listening socket the supervisor bound before forking,
 * instead of binding a new one. Every child accepts from that one
 * socket, so a connection waits in one kernel backlog until any child
 * that is serving accepts it, rather than in the backlog of a child
 * that is booting, draining or dead.
 *
 * The address amphp asks for is ignored: the socket is already bound.
 * It is handed out once, since one server owns it.
 *
 * @internal
 */
final class InheritedServerSocketFactory implements ServerSocketFactory
{
    /** @var resource|null */
    private $socket;

    /**
     * @param resource $socket a listening stream socket
     */
    public function __construct($socket)
    {
        $this->socket = $socket;
    }

    #[\Override]
    public function listen(SocketAddress|string $address, ?BindContext $bindContext = null): ServerSocket
    {
        $socket = $this->socket ?? throw new LogicException('The inherited listening socket was already handed out.');
        $this->socket = null;

        return new ResourceServerSocket($socket, $bindContext ?? new BindContext());
    }
}
