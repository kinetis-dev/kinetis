<?php

declare(strict_types=1);

namespace Kinetis\McpProtocol;

use Kinetis\McpProtocol\Exception\JsonRpcException;
use stdClass;

/**
 * Which MCP era one message speaks, the version it declared and the
 * client capabilities it carried. Derived from the message alone, so the
 * HTTP transport and {@see McpServer} classify every message by the same
 * rule and nothing is remembered between messages.
 *
 * A message is modern when its `params._meta` carries
 * `io.modelcontextprotocol/protocolVersion`, which revision 2026-07-28
 * requires on every request. Every message without that key is legacy and
 * served as revision 2025-06-18, `initialize` included: a legacy client
 * never sends the key, so a modern `initialize` is a modern client calling
 * a method its revision removed.
 *
 * Revision 2026-07-28 declares the client's capabilities on each request,
 * and they hold for that request only. A legacy client declares them once,
 * in `initialize`, which this stateless server does not keep, so a legacy
 * context carries an empty capability object.
 *
 * A modern `tools/call` that retries an {@see InputRequiredResult} also
 * carries the client's `inputResponses` and the `requestState` it echoes;
 * both are null on every other call. `requestState` is exactly the string
 * the client sent, unverified: verifying it is the consumer's job.
 */
final readonly class ProtocolContext
{
    public const string PROTOCOL_VERSION_KEY = 'io.modelcontextprotocol/protocolVersion';

    public const string CLIENT_CAPABILITIES_KEY = 'io.modelcontextprotocol/clientCapabilities';

    private function __construct(
        public bool $modern,
        public string $protocolVersion,
        public stdClass $clientCapabilities,
        public ?stdClass $inputResponses = null,
        public ?string $requestState = null,
    ) {}

    /**
     * This context carrying a retry's `inputResponses` and `requestState`.
     */
    public function withInput(?stdClass $inputResponses, ?string $requestState): self
    {
        return new self(
            $this->modern,
            $this->protocolVersion,
            $this->clientCapabilities,
            $inputResponses,
            $requestState,
        );
    }

    /**
     * Whether the request declared form-mode elicitation: an
     * `elicitation` object that is empty, which the revision reads as
     * form mode, or that carries `form`.
     */
    public function supportsFormElicitation(): bool
    {
        $elicitation = $this->clientCapabilities->elicitation ?? null;

        if (!$elicitation instanceof stdClass) {
            return false;
        }

        return get_object_vars($elicitation) === [] || ($elicitation->form ?? null) instanceof stdClass;
    }

    /**
     * Whether the request declared the `io.modelcontextprotocol/tasks`
     * extension in its capabilities' `extensions`.
     */
    public function supportsTasks(): bool
    {
        $extensions = $this->clientCapabilities->extensions ?? null;

        return $extensions instanceof stdClass
            && ($extensions->{McpServer::TASKS_EXTENSION} ?? null) instanceof stdClass;
    }

    /**
     * The context of a legacy message, and of a call made in-process
     * rather than off the wire.
     */
    public static function legacy(): self
    {
        return new self(false, McpServer::LEGACY_PROTOCOL_VERSION, new stdClass());
    }

    /**
     * @param array<string, mixed> $message a structurally validated message
     */
    public static function isModern(array $message): bool
    {
        return JsonRpcCodec::objectHas(self::meta($message), self::PROTOCOL_VERSION_KEY);
    }

    /**
     * The `_meta` protocol version exactly as $message carries it, of
     * whatever type, or null when it carries none.
     *
     * @param array<string, mixed> $message
     */
    public static function declaredVersion(array $message): mixed
    {
        return JsonRpcCodec::objectGet(self::meta($message), self::PROTOCOL_VERSION_KEY);
    }

    /**
     * The version is checked before the capabilities, because the
     * capability vocabulary belongs to the version.
     *
     * @param array<string, mixed> $message a structurally validated message
     * @throws JsonRpcException -32602 for a malformed version or capability
     *     object, -32022 for a version this server does not implement
     */
    public static function of(array $message): self
    {
        if (!self::isModern($message)) {
            return self::legacy();
        }

        $version = self::declaredVersion($message);

        if (!is_string($version) || $version === '') {
            throw JsonRpcException::invalidParams(
                'The "_meta.' . self::PROTOCOL_VERSION_KEY . '" member must be a non-empty string.',
            );
        }

        if (!in_array($version, McpServer::SUPPORTED_VERSIONS, true)) {
            throw JsonRpcException::unsupportedProtocolVersion($version, McpServer::SUPPORTED_VERSIONS);
        }

        $capabilities = JsonRpcCodec::objectGet(self::meta($message), self::CLIENT_CAPABILITIES_KEY);

        if (!JsonRpcCodec::isJsonObject($capabilities)) {
            throw JsonRpcException::invalidParams(
                'The "_meta.' . self::CLIENT_CAPABILITIES_KEY . '" member is required and must be an object.',
            );
        }

        /** @var stdClass $converted toObjectTree() returns an object for any value isJsonObject() admitted */
        $converted = JsonRpcCodec::toObjectTree($capabilities);

        return new self(true, $version, $converted);
    }

    /**
     * @param array<string, mixed> $message
     */
    private static function meta(array $message): mixed
    {
        return JsonRpcCodec::objectGet($message['params'] ?? null, '_meta');
    }
}
