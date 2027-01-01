<?php

declare(strict_types=1);

namespace Kinetis\Http;

/**
 * The HTTP method of the request in flight.
 *
 * The Kernel binds one into every request's RequestScope before routing,
 * so a request-scoped service can tell an HTTP request from a job, a
 * command or an MCP message (whose scopes never hold one) and a safe
 * request from an unsafe one. Nothing binds it in AppScope.
 */
final readonly class RequestMethod
{
    public function __construct(
        public string $method,
    ) {}

    /**
     * Whether the method is one a client sends expecting no change on
     * the server: GET, HEAD, OPTIONS or QUERY. Methods are compared as
     * sent, case-sensitively.
     */
    public function isSafe(): bool
    {
        return $this->method === 'GET'
            || $this->method === 'HEAD'
            || $this->method === 'OPTIONS'
            || $this->method === 'QUERY';
    }
}
