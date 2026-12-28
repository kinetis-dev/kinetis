<?php

declare(strict_types=1);

namespace Kinetis\McpProtocol\Tests\Fixtures;

use DateTimeImmutable;
use Kinetis\McpProtocol\ElicitationRequest;
use Kinetis\McpProtocol\Exception\JsonRpcException;
use Kinetis\McpProtocol\InputRequiredResult;
use Kinetis\McpProtocol\McpApplication;
use Kinetis\McpProtocol\McpTasks;
use Kinetis\McpProtocol\ProgressEmitter;
use Kinetis\McpProtocol\ProtocolContext;
use Kinetis\McpProtocol\ResourceResult;
use Kinetis\McpProtocol\Task;
use Kinetis\McpProtocol\TaskStatus;
use Kinetis\McpProtocol\ToolDescription;
use Kinetis\McpProtocol\ToolResult;
use stdClass;

/**
 * A consumer that answers every tools/call with a working task and keeps
 * one task of each status, keyed by the status's own name. It records
 * every update and cancellation it receives.
 */
final class TaskProbeApplication implements McpApplication, McpTasks
{
    /** @var list<array{string, stdClass}> */
    public array $updates = [];

    /** @var list<string> */
    public array $cancellations = [];

    public function __construct(private readonly bool $enabled = true) {}

    #[\Override]
    public function tools(): array
    {
        return [new ToolDescription('long', 'Runs as a task.', [])];
    }

    #[\Override]
    public function resources(): array
    {
        return [];
    }

    #[\Override]
    public function callTool(
        string $name,
        stdClass $arguments,
        ProgressEmitter $progress,
        ProtocolContext $protocol,
        ?object $context,
    ): ToolResult|InputRequiredResult|Task {
        return self::task('working', TaskStatus::Working);
    }

    #[\Override]
    public function readResource(string $uri, ?object $context): ResourceResult
    {
        throw JsonRpcException::resourceNotFound($uri);
    }

    #[\Override]
    public function tasksEnabled(): bool
    {
        return $this->enabled;
    }

    #[\Override]
    public function getTask(string $taskId, ProtocolContext $protocol, ?object $context): Task
    {
        return match ($taskId) {
            'working' => self::task($taskId, TaskStatus::Working),
            'input_required' => self::task($taskId, TaskStatus::InputRequired, inputRequests: [
                'approve' => new ElicitationRequest('Proceed?', ['type' => 'object', 'properties' => []]),
            ]),
            'completed' => self::task($taskId, TaskStatus::Completed, result: ToolResult::error('Refused.')),
            'failed' => self::task($taskId, TaskStatus::Failed, error: JsonRpcException::internalError(), message: 'Tool execution failed.'),
            'cancelled' => self::task($taskId, TaskStatus::Cancelled),
            default => throw JsonRpcException::invalidParams('Failed to retrieve task: Task not found'),
        };
    }

    #[\Override]
    public function updateTask(string $taskId, stdClass $inputResponses, ProtocolContext $protocol, ?object $context): void
    {
        $this->getTask($taskId, $protocol, $context);
        $this->updates[] = [$taskId, $inputResponses];
    }

    #[\Override]
    public function cancelTask(string $taskId, ProtocolContext $protocol, ?object $context): void
    {
        $this->getTask($taskId, $protocol, $context);
        $this->cancellations[] = $taskId;
    }

    /**
     * @param array<string, ElicitationRequest> $inputRequests
     */
    private static function task(
        string $id,
        TaskStatus $status,
        array $inputRequests = [],
        ?ToolResult $result = null,
        ?JsonRpcException $error = null,
        ?string $message = null,
    ): Task {
        return new Task(
            $id,
            $status,
            new DateTimeImmutable('2026-12-28T10:00:00+02:00'),
            new DateTimeImmutable('2026-12-28T10:05:00+02:00'),
            3_900_000,
            $message,
            $inputRequests,
            $result,
            $error,
        );
    }
}
