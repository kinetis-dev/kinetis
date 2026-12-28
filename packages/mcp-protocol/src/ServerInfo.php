<?php

declare(strict_types=1);

namespace Kinetis\McpProtocol;

/**
 * The identity an MCP server answers `initialize` and `server/discover`
 * with and states on every modern result, plus the optional
 * instructions a client shows its model. Immutable and set once at
 * construction: nothing about it depends on a message, a client or a
 * connection.
 */
final readonly class ServerInfo
{
    public function __construct(
        public string $name,
        public string $version,
        public ?string $instructions = null,
    ) {}
}
