<?php

declare(strict_types=1);

namespace Kinetis\McpProtocol;

use DateTimeImmutable;
use InvalidArgumentException;
use Kinetis\McpProtocol\Exception\JsonRpcException;

/**
 * One task of the `io.modelcontextprotocol/tasks` extension as its
 * consumer reports it: the handle a `tools/call` answers with instead of
 * its result, and what `tasks/get` answers with later.
 *
 * Each status carries its own detail and no other: the outstanding
 * requests of an `InputRequired` task, the tool result of a `Completed`
 * one, and the JSON-RPC error of a `Failed` one.
 *
 * $ttlMs is how long after $createdAt the task may be discarded, null for
 * never; it may grow as the task is updated. $pollIntervalMs is the
 * polling interval suggested to the client, omitted when null.
 */
final readonly class Task
{
    /**
     * @param array<string, ElicitationRequest> $inputRequests
     * @throws InvalidArgumentException when the detail does not match $status
     */
    public function __construct(
        public string $taskId,
        public TaskStatus $status,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $lastUpdatedAt,
        public ?int $ttlMs,
        public ?string $statusMessage = null,
        public array $inputRequests = [],
        public ?ToolResult $result = null,
        public ?JsonRpcException $error = null,
        public ?int $pollIntervalMs = null,
    ) {
        if ($taskId === '') {
            throw new InvalidArgumentException('A task id must not be empty.');
        }

        if (($status === TaskStatus::InputRequired) !== ($inputRequests !== [])) {
            throw new InvalidArgumentException('Exactly an input_required task carries input requests.');
        }

        if (($status === TaskStatus::Completed) !== ($result !== null)) {
            throw new InvalidArgumentException('Exactly a completed task carries a result.');
        }

        if (($status === TaskStatus::Failed) !== ($error !== null)) {
            throw new InvalidArgumentException('Exactly a failed task carries an error.');
        }
    }
}
