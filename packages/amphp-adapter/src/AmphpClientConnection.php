<?php

declare(strict_types=1);

namespace Kinetis\AmphpAdapter;

use Amp\Http\Server\Driver\Client;
use Kinetis\Runtime\ClientConnectionInterface;

/**
 * Whether one request's client has left, answered by that request's own
 * amphp connection. Created per request: requests in flight on one
 * process each hold their own.
 *
 * amphp's HTTP/1.1 driver stops reading a connection while its request
 * handler runs, so a client that disconnects mid-request is observed
 * once the server writes to the connection or its timeout closes it.
 * This adapter answers a streamed response with `501` instead of writing
 * it incrementally, so during a handler this rarely turns true.
 *
 * @internal
 */
final readonly class AmphpClientConnection implements ClientConnectionInterface
{
    public function __construct(
        private Client $client,
    ) {}

    #[\Override]
    public function isGone(): bool
    {
        return $this->client->isClosed();
    }
}
