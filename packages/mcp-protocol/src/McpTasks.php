<?php

declare(strict_types=1);

namespace Kinetis\McpProtocol;

use Kinetis\McpProtocol\Exception\JsonRpcException;
use stdClass;

/**
 * What an {@see McpApplication} also implements to serve the
 * `io.modelcontextprotocol/tasks` extension: `tasks/get`, `tasks/update`
 * and `tasks/cancel`, and its `tools/call` may then answer a {@see Task}.
 *
 * {@see McpServer} owns the protocol around these methods: it serves them
 * only to a modern request whose client capabilities declare the
 * extension, refusing any other with -32021, validates `taskId` and
 * `inputResponses`, and shapes every result. An implementation answers
 * only for its own tasks, and throws {@see JsonRpcException} with -32602
 * for a task id it does not know, which is also its answer for a task the
 * caller may not see.
 */
interface McpTasks
{
    /**
     * Whether tasks are served at all. False leaves the extension
     * unadvertised and every `tasks/*` method unknown.
     */
    public function tasksEnabled(): bool;

    /**
     * @throws JsonRpcException
     */
    public function getTask(string $taskId, ProtocolContext $protocol, ?object $context): Task;

    /**
     * Delivers the answers to the task's outstanding requests. An answer
     * for a key that is not outstanding is ignored.
     *
     * @throws JsonRpcException -32602 for an answer its request does not admit
     */
    public function updateTask(string $taskId, stdClass $inputResponses, ProtocolContext $protocol, ?object $context): void;

    /**
     * Asks for the task to be cancelled. Cancellation is cooperative: the
     * task may still reach another terminal status.
     *
     * @throws JsonRpcException
     */
    public function cancelTask(string $taskId, ProtocolContext $protocol, ?object $context): void;
}
