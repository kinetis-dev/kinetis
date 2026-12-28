<?php

declare(strict_types=1);

namespace Kinetis\Mcp\Exception;

use Kinetis\McpProtocol\ElicitationRequest;
use Kinetis\McpProtocol\Exception\JsonRpcException;
use RuntimeException;

/**
 * Ends a tool call at {@see \Kinetis\Mcp\Elicitation::elicit()}: either the
 * call needs an answer the client has not given yet, or the answer it gave
 * does not match what was asked. Neither is a tool failure, so a tool lets
 * it propagate; `KinetisMcpApplication` turns the first into an
 * input-required result and the second into its -32602 error.
 *
 * Outside an MCP call (a tool invoked in process through `McpDispatcher`)
 * nobody can be asked, and the exception reaches the caller with a
 * message saying so.
 */
final class ElicitationInterrupt extends RuntimeException
{
    /**
     * @param array<string, mixed> $answers the answers the call had used
     *        before it stopped
     */
    private function __construct(
        string $message,
        public readonly ?string $key,
        public readonly ?ElicitationRequest $request,
        public readonly array $answers,
        public readonly ?JsonRpcException $refusal,
    ) {
        parent::__construct($message);
    }

    /**
     * @param array<string, mixed> $answers
     */
    public static function inputRequired(string $key, ElicitationRequest $request, array $answers): self
    {
        return new self("The tool needs the user's answer to \"{$key}\" before it can continue.", $key, $request, $answers, null);
    }

    public static function invalidAnswer(JsonRpcException $refusal): self
    {
        return new self($refusal->getMessage(), null, null, [], $refusal);
    }
}
