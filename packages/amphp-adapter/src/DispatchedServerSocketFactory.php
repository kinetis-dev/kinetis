<?php

declare(strict_types=1);

namespace Kinetis\AmphpAdapter;

use Amp\Socket\BindContext;
use Amp\Socket\ServerSocket;
use Amp\Socket\ServerSocketFactory;
use Amp\Socket\SocketAddress;
use Kinetis\ProcessSupervisor\DispatchChannel;
use Kinetis\ProcessSupervisor\Supervisor;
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
    private ?DispatchChannel $channel;

    public function __construct(DispatchChannel $channel)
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
