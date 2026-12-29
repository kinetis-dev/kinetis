<?php

declare(strict_types=1);

namespace Kinetis\McpTasks;

use Closure;
use Kinetis\Container\RequestScope;
use Kinetis\Http\CurrentUserInterface;
use Kinetis\Mcp\Elicitation;
use Kinetis\Mcp\KinetisMcpApplication;
use Kinetis\Mcp\McpDispatcher;
use Kinetis\Mcp\McpRegistry;
use Kinetis\Mcp\ProgressReporter;
use Kinetis\McpProtocol\ElicitationRequest;
use Kinetis\McpProtocol\Exception\JsonRpcException;
use Kinetis\McpProtocol\ProgressEmitter;
use Kinetis\McpProtocol\ToolResult;
use Kinetis\McpTasks\Exception\TaskUserUnavailable;
use Kinetis\Persistence\Contract\SqlTransaction;
use Kinetis\Validation\Exception\ValidationException;
use Kinetis\Workflow\Attributes\Workflow;
use Kinetis\Workflow\Exception\WorkflowCancelled;
use Kinetis\Workflow\WorkflowContext;
use LogicException;
use Psr\Log\LoggerInterface;
use stdClass;
use Throwable;

/**
 * One MCP task's run: the tool, called with the task's arguments as the
 * caller that started it, on a queue worker.
 *
 * Every continuation replays run() from the top in a fresh job scope, and
 * with it the tool: everything the tool does before the question it is
 * waiting on runs again on every continuation, as everything before its
 * last elicit() runs again inline. The tool runs in run()'s own body,
 * never inside a step, because its elicit() makes context calls of its
 * own. Each elicit() or elicitAll() records its questions once, in one
 * transaction step that also lists them among the task's outstanding
 * requests, and waits for each one's signal, which `tasks/update` sends
 * with its answer; the task stays input_required until every one is
 * answered.
 *
 * A requested cancellation reaches the tool at its next elicit(), or at
 * its next progress report, which reads the run's cancel flag and records
 * nothing; the run then settles as cancelled.
 *
 * The caller is restored first, through the bound TaskUserResolver, and
 * registered on the job's scope as CurrentUserInterface; a task whose
 * caller cannot be restored fails before any tool code runs. A task
 * started anonymously runs anonymously.
 *
 * The run returns the tool's result, that the tool failed, or that it
 * asked a client that cannot answer a form; the task's last update is
 * recorded with it.
 */
#[Workflow('kinetis.mcp.task')]
final readonly class McpToolTask
{
    public function __construct(
        private TaskStore $store,
        private McpRegistry $registry,
        private RequestScope $scope,
        private LoggerInterface $logger,
    ) {}

    /**
     * @return array{result: array{text: string, isError: bool, structuredContent: ?array<string, mixed>}}|array{failed: true}|array{formsRequired: true}
     */
    public function run(WorkflowContext $wf, string $taskId): array
    {
        $task = $this->store->find($taskId);

        if ($task === null) {
            // Pruned: its run was cancelled with the row's deletion, and
            // ends as that cancellation before anything is replayed.
            $wf->stopIfCancelled();

            throw new LogicException("MCP task {$taskId} has no record, or it expired.");
        }

        $user = $this->restoreUser($taskId, $task['principal_class'], $task['principal_id']);

        if ($user !== null) {
            $this->scope->instance(CurrentUserInterface::class, $user);
        }

        $tool = $this->registry->findTool($task['tool'])
            ?? throw new LogicException("MCP task {$taskId}'s tool \"{$task['tool']}\" is not registered in this worker.");
        /** @var stdClass $arguments */
        $arguments = json_decode($task['arguments'], flags: JSON_THROW_ON_ERROR);
        // What a context call throws through the tool (the run parking
        // for an answer, its cancellation, a lost lease) stops the call:
        // the tool did not fail, and its span says so.
        $stop = null;
        $throughContext = static function (Closure $call) use (&$stop): mixed {
            try {
                return $call();
            } catch (Throwable $e) {
                $stop = $e;

                throw $e;
            }
        };
        // A client that cannot answer a form is never asked: the task
        // ends as failed with the -32021 the same call inline answers.
        $refusal = null;
        /** @param non-empty-array<string, ElicitationRequest> $requests */
        $ask = function (array $requests) use ($wf, $taskId, $task, $throughContext, &$stop, &$refusal): array {
            if (!$task['elicitation']) {
                $stop = $refusal = JsonRpcException::missingRequiredClientCapability(['elicitation' => ['form' => new stdClass()]]);

                throw $refusal;
            }

            /** @var array<string, array{answer: string}> $signals */
            $signals = $throughContext(function () use ($wf, $taskId, $requests): array {
                return $this->awaitAnswers($wf, $taskId, $requests);
            });

            return array_map(static fn (array $signal): mixed => json_decode($signal['answer'], flags: JSON_THROW_ON_ERROR), $signals);
        };

        try {
            $result = KinetisMcpApplication::toolResult(new McpDispatcher($this->scope)->callTool(
                $tool,
                KinetisMcpApplication::hydrationArguments($arguments),
                // Its reports go nowhere; each one is where the tool sees
                // a requested cancellation, which stops the run there.
                new ProgressReporter(new ProgressEmitter(static function () use ($wf, $throughContext): void {
                    $throughContext(static function () use ($wf): void {
                        $wf->stopIfCancelled();
                    });
                })),
                $this->scope,
                new Elicitation([], $ask),
                static function (Throwable $e) use (&$stop): bool {
                    return $e === $stop;
                },
            ));
        } catch (ValidationException $e) {
            $result = ToolResult::error(KinetisMcpApplication::validationFeedback($e));
        } catch (WorkflowCancelled $e) {
            throw $e;
        } catch (Throwable $e) {
            // A context that stopped, waiting for an answer or losing its
            // lease, throws that again at the next call, here: only a
            // failure of the tool itself is recorded as one.
            $this->finish($wf, $taskId);

            if ($e === $refusal) {
                return ['formsRequired' => true];
            }

            $this->logger->error('MCP task {task} tool "{tool}" threw: {message}', [
                'task' => $taskId,
                'tool' => $task['tool'],
                'message' => $e->getMessage(),
                'exception' => $e,
            ]);

            return ['failed' => true];
        }

        $this->finish($wf, $taskId);

        return ['result' => [
            'text' => $result->text,
            'isError' => $result->isError,
            'structuredContent' => $result->structuredContent,
        ]];
    }

    /**
     * Records $requests as outstanding and waits for each one's answer
     * signal, keyed as $requests is.
     *
     * @param non-empty-array<string, ElicitationRequest> $requests
     * @return array<string, ?array<array-key, mixed>>
     */
    private function awaitAnswers(WorkflowContext $wf, string $taskId, array $requests): array
    {
        // One step for every question asked together, so they become
        // outstanding at once.
        $wf->transaction('request:' . implode(',', array_keys($requests)), function (SqlTransaction $tx) use ($taskId, $requests): bool {
            $outstanding = $this->outstanding($taskId, $tx);

            foreach ($requests as $key => $request) {
                $outstanding[$key] = $request->toWire();
            }

            $this->store->setInputRequests($tx, $taskId, $outstanding);

            return true;
        });
        $signals = [];

        foreach (array_keys($requests) as $key) {
            $signals[$key] = $wf->awaitSignal("input:{$key}");
        }

        return $signals;
    }

    private function finish(WorkflowContext $wf, string $taskId): void
    {
        $wf->transaction('task:finished', function (SqlTransaction $tx) use ($taskId): bool {
            $this->store->touch($tx, $taskId);

            return true;
        });
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function outstanding(string $taskId, SqlTransaction $tx): array
    {
        $task = $this->store->find($taskId, $tx) ?? throw new LogicException("MCP task {$taskId} expired while it ran.");

        /** @var array<string, array<string, mixed>> */
        return json_decode($task['input_requests'], true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * The caller the task was started by, or null for an anonymous one.
     *
     * @throws TaskUserUnavailable
     */
    private function restoreUser(string $taskId, ?string $class, ?string $id): ?CurrentUserInterface
    {
        if ($class === null || $id === null) {
            return null;
        }

        if (!$this->scope->isRegistered(TaskUserResolver::class)) {
            throw TaskUserUnavailable::noResolver($taskId);
        }

        /** @var TaskUserResolver $resolver */
        $resolver = $this->scope->get(TaskUserResolver::class);
        /** @var string|int $userId */
        $userId = json_decode($id, flags: JSON_THROW_ON_ERROR);
        $user = $resolver->resolve($class, $userId);

        if ($user === null || $user::class !== $class || $user->id() !== $userId) {
            throw TaskUserUnavailable::notFound($taskId);
        }

        return $user;
    }
}
