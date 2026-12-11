<?php

declare(strict_types=1);

namespace Kinetis\AmphpAdapter\Tests\Support;

use Amp\Socket\BindContext;
use Amp\Socket\ResourceServerSocket;
use Amp\Socket\ServerSocket;
use Amp\Socket\ServerSocketFactory;
use Amp\Socket\SocketAddress;
use LogicException;

/**
 * Hands amphp a listening socket the test bound, instead of binding a
 * new one, so a test runs the adapter in its own process, without the
 * supervisor, on an address it already knows.
 *
 * The address amphp asks for is ignored: the socket is already bound.
 * It is handed out once, since one server owns it.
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
