<?php

declare(strict_types=1);

namespace Kinetis\Neuron;

use Generator;
use Kinetis\Http\EventStream;
use Kinetis\Http\ServerEvent;
use Kinetis\Http\StreamedResponse;
use Kinetis\Runtime\ClientConnectionInterface;
use NeuronAI\Agent\Adapters\AGUIAdapter;
use NeuronAI\Agent\Adapters\VercelAIAdapter;
use NeuronAI\Workflow\Streaming\ProtocolEvent;
use NeuronAI\Workflow\Streaming\SSEEncoder;
use Throwable;

/**
 * An agent run streamed to the browser in a Neuron UI protocol, one
 * Server-Sent Event per protocol event, through
 * {@see \Kinetis\Http\EventStream}.
 *
 * Built for one request, with the adapter the run streams through and
 * that request's client connection.
 *
 * {@link https://kinetis.dev/docs/neuron.html} states the contract.
 */
final readonly class AgentStream
{
    public function __construct(
        private VercelAIAdapter|AGUIAdapter $adapter,
        private ClientConnectionInterface $connection,
    ) {}

    /**
     * $events is the generator `Agent::stream()` returns for a run whose
     * stream adapter is the one given here. It is consumed when the
     * response is emitted, after the status and the adapter's headers.
     *
     * @param Generator<int, ProtocolEvent, mixed, mixed> $events
     */
    public function response(Generator $events): StreamedResponse
    {
        $response = EventStream::response(self::frames($events, $this->adapter, $this->connection), $this->connection);

        /** @var array<string, string> $headers both adapters answer a fixed map of header names to values */
        $headers = $this->adapter->getHeaders();

        foreach ($headers as $name => $value) {
            $response = $response->withHeader($name, $value);
        }

        return $response;
    }

    /**
     * Neuron's own SSE framing, one `data:` line of JSON per protocol
     * event, carried as the ServerEvent it encodes to.
     *
     * The stream ends this generator once the client is gone, at a yield.
     * The run is then drained without writing, so it settles with the
     * stop its client asked for and records its answer.
     *
     * @param Generator<int, ProtocolEvent, mixed, mixed> $run
     * @return Generator<int, ServerEvent>
     */
    private static function frames(
        Generator $run,
        VercelAIAdapter|AGUIAdapter $adapter,
        ClientConnectionInterface $connection,
    ): Generator {
        try {
            foreach (SSEEncoder::encode($run) as $frame) {
                yield self::event($frame);
            }
        } catch (Throwable $failure) {
            // The client has gone: no one reads an error frame, and
            // the stop its departure caused is not a server failure.
            if ($connection->isGone()) {
                return;
            }

            // Empty when the run already sent its error frames.
            foreach ($adapter->error($failure) as $event) {
                yield self::event(SSEEncoder::frame($event));
            }

            throw $failure;
        } finally {
            try {
                while ($run->valid()) {
                    $run->next();
                }
            } catch (Throwable) {
                // Its observers record the failure; no one is left to read it.
            }
        }
    }

    /**
     * SSEEncoder frames an event as `data: <json>\n\n`, and JSON holds no
     * raw line break, so the JSON is the event's single data line.
     */
    private static function event(string $frame): ServerEvent
    {
        return new ServerEvent(\substr($frame, \strlen('data: '), -2));
    }
}
