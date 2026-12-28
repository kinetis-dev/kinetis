<?php

declare(strict_types=1);

namespace Kinetis\Mcp\Attributes;

use Attribute;

/**
 * Exposes a controller method as an MCP tool an AI agent can discover and
 * invoke. Every method parameter becomes a named property of the tool's
 * JSON Schema input (built by Kinetis\Validation\JsonSchema, the same
 * mapping the OpenAPI generator uses); there's no #[Body]/#[Query]
 * distinction here the way there is for HTTP routes, since a tool call's
 * arguments always arrive as one flat named object.
 *
 * `task: true` lets the tool run as a task of the
 * `io.modelcontextprotocol/tasks` extension when a task runner is bound
 * (`kinetis/mcp-tasks`) and the request declares the extension: the call
 * answers a task handle at once and a queue worker runs the tool. Any
 * other call runs it inline, as without the flag.
 */
#[Attribute(Attribute::TARGET_METHOD)]
final readonly class McpTool
{
    public function __construct(
        public string $name,
        public string $description,
        public bool $task = false,
    ) {}
}
