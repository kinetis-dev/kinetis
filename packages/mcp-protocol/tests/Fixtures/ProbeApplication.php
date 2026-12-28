<?php

declare(strict_types=1);

namespace Kinetis\McpProtocol\Tests\Fixtures;

use Kinetis\McpProtocol\ElicitationRequest;
use Kinetis\McpProtocol\ElicitationResponse;
use Kinetis\McpProtocol\Exception\JsonRpcException;
use Kinetis\McpProtocol\InputRequiredResult;
use Kinetis\McpProtocol\McpApplication;
use Kinetis\McpProtocol\ProgressEmitter;
use Kinetis\McpProtocol\ProtocolContext;
use Kinetis\McpProtocol\ResourceDescription;
use Kinetis\McpProtocol\ResourceResult;
use Kinetis\McpProtocol\ToolAnnotations;
use Kinetis\McpProtocol\ToolDescription;
use Kinetis\McpProtocol\ToolResult;
use RuntimeException;
use stdClass;

/**
 * A consumer covering every outcome the server has to carry: a plain
 * tool, one that reports progress, one that refuses, one that throws a
 * protocol error, one that throws something unexpected, one that returns
 * bytes JSON cannot encode, one that raises a protocol error carrying
 * such bytes, structured results (a success, a refusal, an empty
 * document and one JSON cannot encode), an annotated tool, and resources
 * that do the same.
 *
 * Every call records what it received, so a test can assert the exact
 * argument tree and context the server passed through.
 */
final class ProbeApplication implements McpApplication
{
    /** @var list<array{name: string, arguments: stdClass, protocol: ProtocolContext, context: ?object}> */
    public array $calls = [];

    /** @var list<array{uri: string, context: ?object}> */
    public array $reads = [];

    public ?bool $cancellationSeen = null;

    /**
     * @param list<ToolDescription>|null $tools
     * @param list<ResourceDescription>|null $resources
     */
    public function __construct(
        private readonly ?array $tools = null,
        private readonly ?array $resources = null,
    ) {}

    #[\Override]
    public function tools(): array
    {
        return $this->tools ?? [
            new ToolDescription('echo', 'Echoes its arguments.', [
                'type' => 'object',
                'properties' => new stdClass(),
                'additionalProperties' => false,
            ]),
            new ToolDescription('progress', 'Reports progress, then finishes.', []),
            new ToolDescription('refuse', 'Runs and refuses.', []),
            new ToolDescription('protocol_failure', 'Raises a protocol error.', []),
            new ToolDescription('needs_elicitation', 'Needs a client capability.', []),
            new ToolDescription('cancellable', 'Reports progress until cancelled.', []),
            new ToolDescription('needs_input', 'Asks the user to approve, then reports the answer.', []),
            new ToolDescription('explode', 'Throws something unexpected.', []),
            new ToolDescription('unencodable', 'Returns bytes JSON cannot carry.', []),
            new ToolDescription('unencodable_error', 'Raises a protocol error JSON cannot carry.', []),
            new ToolDescription('structured', 'Returns a document as text and as an object.', []),
            new ToolDescription('structured_refusal', 'Refuses with a document as text and as an object.', []),
            new ToolDescription('structured_empty', 'Returns an empty document.', []),
            new ToolDescription('structured_unencodable', 'Returns an object JSON cannot carry.', []),
            new ToolDescription('annotated', 'Carries annotations.', [], new ToolAnnotations(
                readOnly: false,
                destructive: true,
                idempotent: false,
                openWorld: false,
            )),
        ];
    }

    #[\Override]
    public function resources(): array
    {
        return $this->resources ?? [
            new ResourceDescription('probe://text', 'Text', 'A readable page.', 'text/markdown'),
            new ResourceDescription('probe://broken', 'Broken', 'A page that cannot be read.', 'text/markdown'),
            new ResourceDescription('probe://unencodable', 'Unencodable', 'A page JSON cannot carry.', 'text/markdown'),
        ];
    }

    #[\Override]
    public function callTool(
        string $name,
        stdClass $arguments,
        ProgressEmitter $progress,
        ProtocolContext $protocol,
        ?object $context,
    ): ToolResult|InputRequiredResult {
        $this->calls[] = ['name' => $name, 'arguments' => $arguments, 'protocol' => $protocol, 'context' => $context];

        return match ($name) {
            'progress' => $this->reportProgress($progress),
            'refuse' => ToolResult::error('Refused.'),
            'protocol_failure' => throw JsonRpcException::invalidParams('The tool says these params are wrong.'),
            'needs_elicitation' => throw JsonRpcException::missingRequiredClientCapability(['elicitation' => new stdClass()]),
            'cancellable' => $this->untilCancelled($progress),
            'needs_input' => self::approval($protocol),
            'explode' => throw new RuntimeException('A secret path: /etc/passwd'),
            // Valid PHP strings that json_encode() refuses: a consumer
            // chooses these bytes, and the protocol boundary has to
            // survive them.
            'unencodable' => ToolResult::text("\xFF secret-marker"),
            'unencodable_error' => throw JsonRpcException::invalidParams("\xFF secret-marker"),
            'structured' => ToolResult::structured(
                '{"status":"ok","matches":[]}',
                ['status' => 'ok', 'matches' => []],
                false,
            ),
            'structured_refusal' => ToolResult::structured(
                '{"status":"error","code":"probe_refused"}',
                ['status' => 'error', 'code' => 'probe_refused'],
                true,
            ),
            'structured_empty' => ToolResult::structured('{}', [], false),
            // The text encodes and the object does not, so the object is
            // the only thing the boundary can be refusing.
            'structured_unencodable' => ToolResult::structured('{}', ['value' => "\xFF secret-marker"], false),
            default => ToolResult::text(json_encode($arguments, JSON_THROW_ON_ERROR)),
        };
    }

    #[\Override]
    public function readResource(string $uri, ?object $context): ResourceResult
    {
        $this->reads[] = ['uri' => $uri, 'context' => $context];

        if ($uri === 'probe://broken') {
            throw JsonRpcException::internalError('Could not read "probe://broken".');
        }

        if ($uri === 'probe://unencodable') {
            return new ResourceResult($uri, 'text/markdown', "\xFF secret-marker");
        }

        return new ResourceResult($uri, 'text/markdown', "# Probe\n");
    }

    /**
     * Records whether it saw the cancellation before reporting, then
     * reports, which throws once the call is cancelled.
     */
    private function untilCancelled(ProgressEmitter $progress): ToolResult
    {
        $this->cancellationSeen = $progress->isCancelled();
        $progress->report(1);

        return ToolResult::text('not cancelled');
    }

    /**
     * Asks for approval under the key `approve`, then answers with the
     * action the retry carried.
     */
    private static function approval(ProtocolContext $protocol): ToolResult|InputRequiredResult
    {
        $request = new ElicitationRequest('Proceed?', ['type' => 'object', 'properties' => []]);
        $answer = $protocol->inputResponses?->approve ?? null;

        if ($answer === null) {
            return new InputRequiredResult(['approve' => $request], 'opaque-state');
        }

        return ToolResult::text(ElicitationResponse::fromWire($answer, $request, 'approve')->action->value);
    }

    private function reportProgress(ProgressEmitter $progress): ToolResult
    {
        $progress->report(1);
        $progress->report(2, 10, 'halfway');

        return ToolResult::text('done');
    }
}
