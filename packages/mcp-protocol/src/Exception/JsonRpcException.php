<?php

declare(strict_types=1);

namespace Kinetis\McpProtocol\Exception;

use RuntimeException;

/**
 * A JSON-RPC 2.0 error this server answers a request with. Every code it
 * can produce has a named constructor, so a call site cannot invent one
 * and the message a client sees is written in one place per code.
 *
 * A protocol failure is not a tool failure: a tool that ran and refused
 * is an ordinary result carrying `isError: true`. Only a malformed
 * request, a protocol version or header the server refuses, an unknown
 * method, an unknown tool or resource name, a missing client capability,
 * or an unexpected internal failure becomes one of these.
 */
final class JsonRpcException extends RuntimeException
{
    /**
     * @param array<string, mixed>|null $data
     */
    private function __construct(
        string $message,
        public readonly int $rpcCode,
        public readonly ?array $data = null,
    ) {
        parent::__construct($message);
    }

    public static function parseError(): self
    {
        return new self('Parse error.', -32700);
    }

    /**
     * Valid JSON that is not a well-formed JSON-RPC 2.0 message: a
     * missing or wrong `jsonrpc`, a missing or empty `method`, an `id`
     * outside the string/integer domain this revision admits, or a
     * top-level array, meaning batching, which this server does not implement.
     *
     * $message replaces the default only where a transport has a more
     * precise reason of its own, which today is the legacy Streamable HTTP
     * protocol-version header.
     */
    public static function invalidRequest(?string $message = null): self
    {
        return new self($message ?? 'Invalid Request.', -32600);
    }

    public static function methodNotFound(string $method): self
    {
        return new self("Method not found: \"{$method}\".", -32601);
    }

    public static function invalidParams(string $message): self
    {
        return new self($message, -32602);
    }

    /**
     * A `resources/read` naming a URI the server does not serve. The
     * requested URI travels in `data`, where a client can read it without
     * parsing the message.
     *
     * The code is revision 2025-06-18's -32002.
     * {@see \Kinetis\McpProtocol\McpServer} answers a
     * modern request with -32602 instead, through {@see inModernEra()}.
     */
    public static function resourceNotFound(string $uri): self
    {
        return new self("Resource not found: \"{$uri}\".", -32002, ['uri' => $uri]);
    }

    /**
     * Revision 2026-07-28's HTTP header validation failure: a required
     * `MCP-Protocol-Version`, `Mcp-Method` or `Mcp-Name` header is missing
     * or malformed, or its value differs from the body.
     */
    public static function headerMismatch(string $message): self
    {
        return new self($message, -32020);
    }

    /**
     * Answering this request needs a capability the client did not declare
     * in this request's `clientCapabilities`. $requiredCapabilities names
     * them in the `ClientCapabilities` shape, for example
     * `['elicitation' => new stdClass()]`.
     *
     * @param non-empty-array<string, mixed> $requiredCapabilities
     */
    public static function missingRequiredClientCapability(array $requiredCapabilities): self
    {
        return new self(
            'Missing required client capability.',
            -32021,
            ['requiredCapabilities' => (object) $requiredCapabilities],
        );
    }

    /**
     * @param list<string> $supported
     */
    public static function unsupportedProtocolVersion(string $requested, array $supported): self
    {
        return new self(
            'Unsupported protocol version.',
            -32022,
            ['supported' => $supported, 'requested' => $requested],
        );
    }

    /**
     * This error as revision 2026-07-28 states it: resource not found is
     * -32602 there, with the same message and data. Every other error is
     * returned unchanged.
     */
    public function inModernEra(): self
    {
        return $this->rpcCode === -32002 ? new self($this->getMessage(), -32602, $this->data) : $this;
    }

    /**
     * The envelope an internal failure becomes. $message is written by
     * the server or by the consumer that raised it, never lifted from a
     * caught exception: that text can carry SQL, a filesystem path, a
     * URL or a credential, none of which belongs to a remote caller.
     */
    public static function internalError(string $message = 'Internal error.'): self
    {
        return new self($message, -32603);
    }
}
