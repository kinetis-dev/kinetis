<?php

declare(strict_types=1);

namespace Kinetis\McpProtocol;

use InvalidArgumentException;

/**
 * What a `tools/call` that cannot finish without the user answers with
 * instead of a {@see ToolResult}: revision 2026-07-28's
 * `InputRequiredResult`. The client gathers the answers to $inputRequests
 * and retries the same call with them as `inputResponses`, echoing
 * $requestState unchanged.
 *
 * $requestState is opaque to this package. The consumer produces it and,
 * on the retry, receives it back in {@see ProtocolContext::$requestState}
 * to verify: it passes through the client, so its integrity is the
 * consumer's to protect.
 *
 * Only a modern client can be asked: {@see McpServer} sends this only
 * when the request declared the form `elicitation` capability, refuses it
 * with -32021 otherwise, and answers a legacy call that returns one with
 * an error result, since revision 2025-06-18 has no way to ask without a
 * session.
 */
final readonly class InputRequiredResult
{
    /**
     * @param array<string, ElicitationRequest> $inputRequests at least one,
     *        keyed by the identifiers the retry's `inputResponses` answers under
     */
    public function __construct(
        public array $inputRequests,
        public ?string $requestState,
    ) {
        if ($inputRequests === []) {
            throw new InvalidArgumentException('An input-required result must ask for at least one input.');
        }
    }
}
