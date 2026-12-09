<?php

declare(strict_types=1);

namespace Kinetis\Tests\Fixtures;

use Kinetis\Runtime\ClientConnectionInterface;
use Kinetis\Runtime\Exception\ClientGoneException;
use Kinetis\Runtime\ResponseWriter;

/**
 * Records each write as the client would receive it. With
 * $goneAfterWrites, the client leaves once that many writes went
 * through: every later write throws, and {@see connection()} reports it
 * gone.
 */
final class RecordingResponseWriter implements ResponseWriter
{
    /** @var list<string> */
    public array $writes = [];

    public function __construct(
        private readonly ?int $goneAfterWrites = null,
    ) {}

    #[\Override]
    public function write(string $bytes): void
    {
        if ($this->isGone()) {
            throw new ClientGoneException();
        }

        $this->writes[] = $bytes;
    }

    public function body(): string
    {
        return implode('', $this->writes);
    }

    public function isGone(): bool
    {
        return $this->goneAfterWrites !== null && \count($this->writes) >= $this->goneAfterWrites;
    }

    /**
     * The client connection of the same client.
     */
    public function connection(): ClientConnectionInterface
    {
        return new readonly class ($this) implements ClientConnectionInterface {
            public function __construct(private RecordingResponseWriter $writer) {}

            #[\Override]
            public function isGone(): bool
            {
                return $this->writer->isGone();
            }
        };
    }
}
