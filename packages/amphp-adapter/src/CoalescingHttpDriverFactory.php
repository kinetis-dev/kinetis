<?php

declare(strict_types=1);

namespace Kinetis\AmphpAdapter;

use Amp\Http\Server\Driver\Client;
use Amp\Http\Server\Driver\HttpDriver;
use Amp\Http\Server\Driver\HttpDriverFactory;
use Amp\Http\Server\ErrorHandler;
use Amp\Http\Server\RequestHandler;

/**
 * The drivers $factory creates, each writing its connection through a
 * {@see CoalescingWritableStream}, so a buffered response leaves in one
 * `send()` instead of one per header block and body chunk.
 *
 * Every driver is wrapped, HTTP/2 included; the stream preserves byte
 * order, backpressure and failures for any writer. The adapter itself
 * serves HTTP/1.1 only: it listens without TLS, so no client negotiates
 * `h2`, and amphp's `h2c` upgrade is off by default.
 *
 * @internal
 */
final readonly class CoalescingHttpDriverFactory implements HttpDriverFactory
{
    public function __construct(
        private HttpDriverFactory $factory,
    ) {}

    #[\Override]
    public function createHttpDriver(
        RequestHandler $requestHandler,
        ErrorHandler $errorHandler,
        Client $client,
    ): HttpDriver {
        return new CoalescingHttpDriver($this->factory->createHttpDriver($requestHandler, $errorHandler, $client));
    }

    #[\Override]
    public function getApplicationLayerProtocols(): array
    {
        return $this->factory->getApplicationLayerProtocols();
    }
}
