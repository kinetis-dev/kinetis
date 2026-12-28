<?php

declare(strict_types=1);

namespace Kinetis\Mcp;

use InvalidArgumentException;
use Kinetis\Mcp\Exception\ElicitationInterrupt;
use Kinetis\McpProtocol\ElicitationRequest;
use Kinetis\McpProtocol\ElicitationResponse;
use Kinetis\McpProtocol\Exception\JsonRpcException;

/**
 * Injected into a tool method by type, like {@see ProgressReporter}, so
 * the tool can ask the user for input in the middle of a call: an
 * approval, a choice, a value.
 *
 * Revision 2026-07-28 asks without holding the call open. The first time
 * a tool reaches elicit() for a key, the call stops and the client is
 * answered with the request. The client gathers the answer and calls the
 * tool again, with the same arguments, and the tool runs from the start;
 * this time elicit() returns the answer. A tool that asks several things
 * stops once per new key, and the answers it already received come back
 * on every later run. So everything a tool does before its last elicit()
 * runs more than once, and a tool that changes anything does it after
 * its last answer.
 *
 * One instance per call, holding that call's answers and nothing else.
 */
final class Elicitation
{
    /** @var array<string, array<string, mixed>> the answers this run has used, by key, as checked */
    private array $used = [];

    /**
     * @param array<string, mixed> $answers the call's answers by key, still
     *        as the client sent them
     */
    public function __construct(private readonly array $answers = []) {}

    /**
     * The user's answer to $message under $key, checked against
     * $requestedSchema: a flat object whose properties are strings,
     * numbers, integers, booleans or enums; `['type' => 'object',
     * 'properties' => []]` asks for approval alone. Check
     * {@see ElicitationResponse::accepted()} before acting: the user can
     * decline or cancel.
     *
     * $key names this question across the call's rounds, so it must be
     * the same on every run and unique within the call.
     *
     * @param array<string, mixed> $requestedSchema
     * @throws ElicitationInterrupt when the answer is still to be asked
     *     for, or does not match the schema; let it propagate
     * @throws InvalidArgumentException when $requestedSchema is outside the
     *     subset an elicitation may carry
     */
    public function elicit(string $key, string $message, array $requestedSchema): ElicitationResponse
    {
        $request = new ElicitationRequest($message, $requestedSchema);

        if (!array_key_exists($key, $this->answers)) {
            throw ElicitationInterrupt::inputRequired($key, $request, $this->used);
        }

        try {
            $response = ElicitationResponse::fromWire($this->answers[$key], $request, $key);
        } catch (JsonRpcException $refusal) {
            throw ElicitationInterrupt::invalidAnswer($refusal);
        }

        // Kept as checked rather than as sent, so a later round's state
        // carries the answer and nothing else the client added to it.
        $this->used[$key] = [
            'action' => $response->action->value,
            ...($response->accepted() ? ['content' => (object) $response->content] : []),
        ];

        return $response;
    }
}
