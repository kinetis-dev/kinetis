<?php

declare(strict_types=1);

namespace Kinetis\Webhooks\Tests\Fixtures;

use Amp\Cancellation;
use Amp\Socket\ConnectContext;
use Amp\Socket\ConnectException;
use Amp\Socket\Socket;
use Amp\Socket\SocketAddress;
use Amp\Socket\SocketConnector;

/** Records every dial and refuses it, so the guard tries the next address. */
final class RecordingConnector implements SocketConnector
{
    /** @var list<array{string, ?ConnectContext}> */
    public array $dialled = [];

    public function connect(SocketAddress|string $uri, ?ConnectContext $context = null, ?Cancellation $cancellation = null): Socket
    {
        $this->dialled[] = [(string) $uri, $context];

        throw new ConnectException("refused {$uri}");
    }
}
