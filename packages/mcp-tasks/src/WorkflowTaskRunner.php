<?php

declare(strict_types=1);

namespace Kinetis\McpTasks;

use DateTimeImmutable;
use Kinetis\Http\CurrentUserInterface;
use Kinetis\Mcp\McpTaskRunner;
use Kinetis\McpProtocol\ElicitationRequest;
use Kinetis\McpProtocol\ElicitationResponse;
use Kinetis\McpProtocol\Exception\JsonRpcException;
use Kinetis\McpProtocol\Task;
use Kinetis\McpProtocol\TaskStatus;
use Kinetis\McpProtocol\ToolResult;
use Kinetis\Persistence\Contract\SqlTransaction;
use Kinetis\Workflow\Exception\WorkflowCancelled;
use Kinetis\Workflow\Exception\WorkflowNotRunning;
use Kinetis\Workflow\WorkflowState;
use Kinetis\Workflow\Workflows;
use stdClass;

/**
 * MCP tasks as `kinetis/workflow` runs: each task is a run of
 * {@see McpToolTask}, and its row in {@see TaskStore} binds it to the
 * caller that started it.
 *
 * A task's id is 32 random hex digits. Its row keeps the SHA-256 of the
 * caller's class and id, and every find(), update() and cancel() compares
 * the caller's own: a task answers only the caller that started it, and
 * reads to anyone else, as to everyone once it has expired, as no task
 * at all. A task started without an authenticated caller (an
 * `MCP_HTTP_PUBLIC` endpoint, stdio) belongs to every anonymous caller,
 * so its id is the only secret guarding it.
 *
 * Status follows the run: completed with the tool's result, failed with
 * -32021 naming form elicitation when the tool asked a client that cannot
 * answer, failed with a generic -32603 when the tool threw or the task
 * could not run at all,
 * cancelled once a cancellation reached it, and while it runs,
 * input_required when it waits on a request and working otherwise. A
 * requested cancellation drops the outstanding requests, so the task
 * reads as working until the cancellation settles.
 *
 * Application-scoped and request-neutral.
 */
final readonly class WorkflowTaskRunner implements McpTaskRunner
{
    private const string ANONYMOUS = 'anonymous';

    public function __construct(
        private Workflows $workflows,
        private TaskStore $store,
    ) {}

    #[\Override]
    public function start(string $tool, stdClass $arguments, ?CurrentUserInterface $user, bool $canElicit): Task
    {
        $taskId = bin2hex(random_bytes(16));
        $encoded = json_encode($arguments, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        // Committed before returning, the row and the run together, so the
        // handle answered at once can be found at once.
        $this->store->transaction(function (SqlTransaction $tx) use ($taskId, $tool, $encoded, $user, $canElicit): void {
            $this->store->insert(
                $tx,
                $taskId,
                self::principalHash($user),
                $user === null ? null : $user::class,
                $user === null ? null : json_encode($user->id(), JSON_THROW_ON_ERROR),
                $tool,
                $encoded,
                $canElicit,
            );
            $this->workflows->start(McpToolTask::class, ['taskId' => $taskId], id: self::runId($taskId), on: $tx);
        });

        return $this->find($taskId, $user) ?? throw JsonRpcException::internalError();
    }

    #[\Override]
    public function find(string $taskId, ?CurrentUserInterface $user): ?Task
    {
        $row = $this->owned($taskId, $user);

        if ($row === null) {
            return null;
        }

        $status = $this->workflows->status(self::runId($taskId));

        if ($status === null) {
            return null;
        }

        $created = (new DateTimeImmutable())->setTimestamp($row['created_at']);
        $updated = (new DateTimeImmutable())->setTimestamp($row['last_updated_at']);
        // The extension counts the TTL from creation; it runs here from
        // the last update, so the value grows as the task is updated.
        $ttlMs = ($row['last_updated_at'] + $this->store->ttlSeconds - $row['created_at']) * 1000;
        $task = static function (
            TaskStatus $status,
            ?string $statusMessage = null,
            array $inputRequests = [],
            ?ToolResult $result = null,
            ?JsonRpcException $error = null,
        ) use ($taskId, $created, $updated, $ttlMs): Task {
            /** @var array<string, ElicitationRequest> $inputRequests */
            return new Task($taskId, $status, $created, $updated, $ttlMs, $statusMessage, $inputRequests, $result, $error);
        };

        if ($status->state === WorkflowState::Completed) {
            /** @var array{result?: array{text: string, isError: bool, structuredContent: ?array<string, mixed>}, formsRequired?: true} $result */
            $result = $status->result;

            return match (true) {
                isset($result['result']) => $task(TaskStatus::Completed, result: self::toolResult($result['result'])),
                isset($result['formsRequired']) => $task(
                    TaskStatus::Failed,
                    statusMessage: 'The tool asked for input the client cannot give.',
                    error: JsonRpcException::missingRequiredClientCapability(['elicitation' => ['form' => new stdClass()]]),
                ),
                default => $task(TaskStatus::Failed, statusMessage: 'Tool execution failed.', error: JsonRpcException::internalError()),
            };
        }

        if ($status->state === WorkflowState::Failed) {
            return $status->failureClass === WorkflowCancelled::class
                ? $task(TaskStatus::Cancelled)
                : $task(TaskStatus::Failed, statusMessage: 'The task could not run.', error: JsonRpcException::internalError());
        }

        $outstanding = self::requests($row['input_requests']);

        return $outstanding === []
            ? $task(TaskStatus::Working)
            : $task(TaskStatus::InputRequired, inputRequests: $outstanding);
    }

    #[\Override]
    public function update(string $taskId, ?CurrentUserInterface $user, stdClass $inputResponses): bool
    {
        $row = $this->owned($taskId, $user);

        if ($row === null) {
            return false;
        }

        $outstanding = self::requests($row['input_requests']);
        $answers = [];

        // Every answer is checked before any is delivered, so a refused
        // update delivers none of its answers.
        foreach ($outstanding as $key => $request) {
            if (property_exists($inputResponses, $key)) {
                $answers[$key] = ElicitationResponse::fromWire($inputResponses->{$key}, $request, $key);
            }
        }

        if ($answers === []) {
            return true;
        }

        $this->store->transaction(function (SqlTransaction $tx) use ($taskId, $answers): void {
            $this->deliver($tx, $taskId, $answers);
        });

        return true;
    }

    /**
     * Signals each answer whose request is still outstanding, as read in
     * $tx, and drops it from the outstanding requests.
     *
     * @param array<string, ElicitationResponse> $answers
     */
    private function deliver(SqlTransaction $tx, string $taskId, array $answers): void
    {
        $current = $this->store->find($taskId, $tx);
        /** @var array<string, array<string, mixed>> $remaining */
        $remaining = $current === null ? [] : json_decode($current['input_requests'], true, flags: JSON_THROW_ON_ERROR);

        foreach ($answers as $key => $response) {
            if (!isset($remaining[$key])) {
                continue;
            }

            $answer = json_encode([
                'action' => $response->action->value,
                ...($response->accepted() ? ['content' => (object) $response->content] : []),
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            try {
                $this->workflows->signal(self::runId($taskId), "input:{$key}", ['answer' => $answer], $tx);
            } catch (WorkflowNotRunning) {
                // Settled since it was read: nothing is waiting.
            }

            unset($remaining[$key]);
        }

        $this->store->setInputRequests($tx, $taskId, $remaining);
    }

    #[\Override]
    public function cancel(string $taskId, ?CurrentUserInterface $user): bool
    {
        if ($this->owned($taskId, $user) === null) {
            return false;
        }

        $this->store->transaction(function (SqlTransaction $tx) use ($taskId): void {
            // False for a run that has already settled: nothing to cancel.
            // A cancelled run answers no question, so its outstanding ones
            // are dropped: the task reads as working until the
            // cancellation settles, and a later answer is ignored as not
            // outstanding.
            if ($this->workflows->cancel(self::runId($taskId), $tx)) {
                $this->store->setInputRequests($tx, $taskId, []);
            }
        });

        return true;
    }

    /**
     * Deletes every expired task, in batches of {@see TaskStore::BATCH},
     * and cancels its run in the same transaction. Nothing answers a
     * question an expired task asked, so without the cancellation its run
     * would wait for that answer forever and `workflow:prune` would never
     * delete it. The cancelled run's continuation no longer finds the
     * task and stops there, before replaying anything, so the run settles
     * as cancelled and `workflow:prune` deletes it.
     * A run that has already settled is left as it is.
     *
     * @return int the tasks deleted
     */
    public function prune(): int
    {
        $deleted = 0;

        do {
            $ids = $this->store->expired();

            if ($ids !== []) {
                $deleted += $this->store->transaction(function (SqlTransaction $tx) use ($ids): int {
                    foreach ($ids as $taskId) {
                        $this->workflows->cancel(self::runId($taskId), $tx);
                    }

                    return $this->store->deleteExpired($tx, $ids);
                });
            }
        } while (\count($ids) === TaskStore::BATCH);

        return $deleted;
    }

    /**
     * The task's row when it exists, has not expired, and belongs to $user.
     *
     * @return array{task_id: string, principal_hash: string, principal_class: ?string, principal_id: ?string, tool: string, arguments: string, elicitation: bool, input_requests: string, created_at: int, last_updated_at: int}|null
     */
    private function owned(string $taskId, ?CurrentUserInterface $user): ?array
    {
        if (preg_match('/^[0-9a-f]{32}$/D', $taskId) !== 1) {
            return null;
        }

        $row = $this->store->find($taskId);

        return $row !== null && hash_equals($row['principal_hash'], self::principalHash($user)) ? $row : null;
    }

    /**
     * SHA-256 of the caller's class and its id with the id's type kept,
     * or of the anonymous caller.
     */
    public static function principalHash(?CurrentUserInterface $user): string
    {
        return hash('sha256', $user === null
            ? self::ANONYMOUS
            : $user::class . "\0" . json_encode($user->id(), JSON_THROW_ON_ERROR));
    }

    private static function runId(string $taskId): string
    {
        return "mcp-task:{$taskId}";
    }

    /**
     * @return array<string, ElicitationRequest>
     */
    private static function requests(string $json): array
    {
        $requests = [];

        /** @var array<string, array{params: array{message: string, requestedSchema: array<string, mixed>}}> $wire */
        $wire = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        foreach ($wire as $key => $request) {
            $requests[$key] = new ElicitationRequest($request['params']['message'], $request['params']['requestedSchema']);
        }

        return $requests;
    }

    /**
     * @param array{text: string, isError: bool, structuredContent: ?array<string, mixed>} $result
     */
    private static function toolResult(array $result): ToolResult
    {
        return match (true) {
            $result['structuredContent'] !== null => ToolResult::structured($result['text'], $result['structuredContent'], $result['isError']),
            $result['isError'] => ToolResult::error($result['text']),
            default => ToolResult::text($result['text']),
        };
    }
}
