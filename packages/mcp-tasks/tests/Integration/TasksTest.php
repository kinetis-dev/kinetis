<?php

declare(strict_types=1);

namespace Kinetis\McpTasks\Tests\Integration;

use Kinetis\Config\Config;
use Kinetis\Container\AppScope;
use Kinetis\Container\RequestScope;
use Kinetis\Http\CurrentUserInterface;
use Kinetis\Instrumentation\NullTelemetry;
use Kinetis\Instrumentation\Telemetry;
use Kinetis\Instrumentation\TelemetryInterface;
use Kinetis\Mcp\McpRegistry;
use Kinetis\McpProtocol\JsonObject;
use Kinetis\McpProtocol\McpServer;
use Kinetis\McpProtocol\ProtocolContext;
use Kinetis\McpTasks\McpToolTask;
use Kinetis\McpTasks\TaskStore;
use Kinetis\McpTasks\TaskUserResolver;
use Kinetis\McpTasks\Tests\Fixtures\TaskToolRuns;
use Kinetis\McpTasks\Tests\Fixtures\TaskTools;
use Kinetis\McpTasks\Tests\Fixtures\TestUser;
use Kinetis\McpTasks\Tests\Fixtures\TestUserResolver;
use Kinetis\McpTasks\WorkflowTaskRunner;
use Kinetis\Migrations\Migration;
use Kinetis\Persistence\ConnectionDefinition;
use Kinetis\Persistence\ConnectionOptions;
use Kinetis\Persistence\Contract\MysqlLink;
use Kinetis\Persistence\Contract\PostgresLink;
use Kinetis\Persistence\SqlConnectionFactory;
use Kinetis\Queue\QueueInterface;
use Kinetis\Queue\QueueWorker;
use Kinetis\QueueSql\SqlQueue;
use Kinetis\Workflow\Exception\WorkflowCancelled;
use Kinetis\Workflow\WorkflowEngine;
use Kinetis\Workflow\WorkflowRegistry;
use Kinetis\Workflow\WorkflowState;
use Kinetis\Workflow\Workflows;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * MCP tasks end to end on a real database and a real SQL queue worker:
 * the shared server, kinetis/mcp's adapter, this package's runner, and
 * kinetis/workflow running the tool. Environment-gated: MYSQL_HOST for
 * the MySQL family, POSTGRES_HOST for Postgres.
 */
final class TasksTest extends TestCase
{
    private const array TASKS = ['extensions' => ['io.modelcontextprotocol/tasks' => []]];

    private const array TASKS_AND_FORMS = [...self::TASKS, 'elicitation' => ['form' => []]];

    private MysqlLink|PostgresLink $link;

    private AppScope $app;

    private SqlQueue $queue;

    private int $now;

    /** @var list<string> */
    private array $errors = [];

    protected function setUp(): void
    {
        TaskToolRuns::$runs = [];
        TaskToolRuns::$onStep = null;
        $this->now = time();
    }

    protected function tearDown(): void
    {
        if (isset($this->app)) {
            $this->app->dispose();
        }

        if (isset($this->link)) {
            $this->link->close();
        }
    }

    /**
     * @return iterable<string, array{'mysql'|'pgsql'}>
     */
    public static function dialects(): iterable
    {
        yield 'MySQL family' => ['mysql'];
        yield 'Postgres' => ['pgsql'];
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_a_task_is_found_the_moment_it_is_answered_and_completes_on_a_worker(string $dialect): void
    {
        $this->boot($dialect);

        $handle = $this->call('tools/call', ['name' => 'build_report', 'arguments' => ['rows' => 3]], self::TASKS)['result'];

        self::assertSame('task', $handle['resultType']);
        self::assertSame('working', $handle['status']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $handle['taskId']);
        self::assertSame(1, $this->rows('SELECT COUNT(*) AS n FROM kinetis_mcp_tasks WHERE task_id = ?', $handle['taskId']));
        self::assertSame(86_400_000, $handle['ttlMs']);
        self::assertSame('working', $this->get($handle['taskId'])['status']);
        self::assertSame([], TaskToolRuns::$runs, 'nothing ran before a worker took the task');

        $this->work();

        $task = $this->get($handle['taskId']);
        self::assertSame('completed', $task['status']);
        self::assertSame(['content' => [['type' => 'text', 'text' => '{"rows":3}']], 'isError' => false], $task['result']);
        self::assertSame([], $this->errors);
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_a_tool_that_refuses_completes_with_its_error_result(string $dialect): void
    {
        $this->boot($dialect);
        $id = $this->start('refuse', []);
        $this->work();

        $task = $this->get($id);
        self::assertSame('completed', $task['status']);
        self::assertTrue($task['result']['isError']);
        self::assertSame('Refused.', $task['result']['content'][0]['text']);
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_a_tool_that_throws_fails_its_task_with_a_generic_error(string $dialect): void
    {
        $this->boot($dialect);
        $id = $this->start('explode', []);
        $this->work();

        $task = $this->get($id);
        self::assertSame('failed', $task['status']);
        self::assertSame(['code' => -32603, 'message' => 'Internal error.'], $task['error']);
        self::assertStringNotContainsString('passwd', (string) json_encode($task));
        self::assertCount(1, $this->errors, 'the real exception is logged');
    }

    /**
     * The tool re-runs from the top on the continuation that delivers
     * the answer, and the answer is checked before it is delivered.
     *
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_a_task_that_asks_waits_for_tasks_update_and_completes_with_the_answer(string $dialect): void
    {
        $this->boot($dialect);
        $id = $this->start('approve_refund', ['orderId' => 7], self::TASKS_AND_FORMS);
        $this->work();

        $waiting = $this->get($id);
        self::assertSame('input_required', $waiting['status']);
        self::assertSame(['confirm' => [
            'method' => 'elicitation/create',
            'params' => [
                'mode' => 'form',
                'message' => 'Refund order 7?',
                'requestedSchema' => ['type' => 'object', 'properties' => ['reason' => ['type' => 'string', 'maxLength' => 10]]],
            ],
        ]], $waiting['inputRequests']);

        $refused = $this->call('tasks/update', ['taskId' => $id, 'inputResponses' => ['confirm' => ['action' => 'accept', 'content' => ['reason' => 5]]]], self::TASKS);
        self::assertSame(-32602, $refused['error']['code']);
        self::assertSame('input_required', $this->get($id)['status'], 'a refused answer is not delivered');

        $ack = $this->call('tasks/update', ['taskId' => $id, 'inputResponses' => [
            'confirm' => ['action' => 'accept', 'content' => ['reason' => 'damaged']],
            'unasked' => ['action' => 'accept'],
        ]], self::TASKS);
        self::assertSame(['resultType' => 'complete'], array_diff_key($ack['result'], ['_meta' => true]));
        self::assertSame('working', $this->get($id)['status']);

        $this->work();

        $done = $this->get($id);
        self::assertSame('completed', $done['status']);
        self::assertSame('{"refunded":7,"reason":"damaged"}', $done['result']['content'][0]['text']);
        self::assertSame([
            'approve_refund before asking',
            'approve_refund before asking',
            'approve_refund after the answer',
        ], TaskToolRuns::$runs);
    }

    /**
     * Both questions are outstanding at once; answering one leaves the
     * other outstanding, and the task completes once both are answered.
     *
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_questions_asked_together_are_outstanding_together_and_may_be_answered_one_at_a_time(string $dialect): void
    {
        $this->boot($dialect);
        $id = $this->start('plan_trip', [], self::TASKS_AND_FORMS);
        $this->work();

        $waiting = $this->get($id);
        self::assertSame('input_required', $waiting['status']);
        self::assertSame(['dates', 'seat'], array_keys($waiting['inputRequests']));

        $ack = $this->call('tasks/update', ['taskId' => $id, 'inputResponses' => ['seat' => ['action' => 'accept', 'content' => ['seat' => 'aisle']]]], self::TASKS);
        self::assertSame('complete', $ack['result']['resultType']);
        self::assertSame(['dates'], array_keys($this->get($id)['inputRequests']));
        $this->work();

        $still = $this->get($id);
        self::assertSame('input_required', $still['status'], 'one answer of two does not finish it');
        self::assertSame(['dates'], array_keys($still['inputRequests']));

        $this->call('tasks/update', ['taskId' => $id, 'inputResponses' => ['dates' => ['action' => 'accept', 'content' => ['dates' => 'May 4-9']]]], self::TASKS);
        $this->work();

        $done = $this->get($id);
        self::assertSame('completed', $done['status']);
        self::assertSame('{"dates":"May 4-9","seat":"aisle"}', $done['result']['content'][0]['text']);
        self::assertSame([], $this->errors);
    }

    /**
     * Parking for an answer and being cancelled stop the tool; neither is
     * the tool failing, so its span ends without a failure.
     *
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_a_tool_parked_or_cancelled_in_its_task_ends_its_span_without_a_failure(string $dialect): void
    {
        $ended = [];
        $backend = $this->createStub(TelemetryInterface::class);
        $backend->method('toolCallStarted')->willReturn('span');
        $backend->method('toolCallEnded')->willReturnCallback(static function (mixed $token, ?Throwable $failure) use (&$ended): void {
            $ended[] = $failure;
        });
        Telemetry::global()->swap($backend);

        try {
            $this->boot($dialect);
            $id = $this->start('approve_refund', ['orderId' => 7], self::TASKS_AND_FORMS);
            $this->work();
            self::assertSame('input_required', $this->get($id)['status']);

            $this->call('tasks/cancel', ['taskId' => $id], self::TASKS);
            $this->work();
            self::assertSame('cancelled', $this->get($id)['status']);
        } finally {
            Telemetry::global()->swap(new NullTelemetry());
        }

        self::assertSame([null, null], $ended, 'one span for the run that parked, one for the run the cancellation stopped');
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_a_task_whose_client_cannot_answer_a_form_fails_when_it_asks(string $dialect): void
    {
        $this->boot($dialect);
        $id = $this->start('approve_refund', ['orderId' => 7]);
        $this->work();

        $task = $this->get($id);
        self::assertSame('failed', $task['status']);
        self::assertSame(-32021, $task['error']['code'], 'the call inline is answered the same way');
        self::assertEquals(['requiredCapabilities' => ['elicitation' => ['form' => []]]], $task['error']['data']);
        self::assertSame([], $this->errors, 'the client lacking a capability is not a tool failure');
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_a_cancelled_task_reads_as_cancelled(string $dialect): void
    {
        $this->boot($dialect);
        $id = $this->start('approve_refund', ['orderId' => 7], self::TASKS_AND_FORMS);
        $this->work();
        self::assertSame('input_required', $this->get($id)['status']);

        $ack = $this->call('tasks/cancel', ['taskId' => $id], self::TASKS);
        self::assertSame('complete', $ack['result']['resultType']);
        $pending = $this->get($id);
        self::assertSame('working', $pending['status'], 'a requested cancellation drops the question nobody will act on');
        self::assertArrayNotHasKey('inputRequests', $pending);
        $this->work();

        self::assertSame('cancelled', $this->get($id)['status']);
    }

    /**
     * The cancellation reaches a tool that never asks at its next progress
     * report, while it runs.
     *
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_a_running_task_is_cancelled_at_its_next_progress_report(string $dialect): void
    {
        $this->boot($dialect);
        $id = $this->start('long_job', []);
        TaskToolRuns::$onStep = function (int $step) use ($id): void {
            if ($step === 2) {
                self::assertSame('complete', $this->call('tasks/cancel', ['taskId' => $id], self::TASKS)['result']['resultType']);
            }
        };
        $this->work();

        self::assertSame('cancelled', $this->get($id)['status']);
        self::assertSame(['long_job step 1', 'long_job step 2'], TaskToolRuns::$runs, 'the report after the cancellation stopped it');
        self::assertSame([], $this->errors);
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_an_expired_task_reads_as_nonexistent_and_is_pruned(string $dialect): void
    {
        $this->boot($dialect);
        $id = $this->start('build_report', ['rows' => 1]);
        $this->work();

        $this->now += 86_400;
        self::assertSame('completed', $this->get($id)['status'], 'alive for its whole TTL after its last update');
        self::assertSame(0, $this->prune());

        $this->now += 1;
        $expired = $this->call('tasks/get', ['taskId' => $id], self::TASKS);
        self::assertSame(-32602, $expired['error']['code']);
        self::assertSame(1, $this->prune());
        self::assertSame(0, $this->rows('SELECT COUNT(*) AS n FROM kinetis_mcp_tasks WHERE task_id = ?', $id));
    }

    /**
     * A task left waiting on a question nobody answers: pruning it cancels
     * its run, which settles as cancelled, so workflow:prune can delete it.
     *
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_pruning_an_abandoned_task_settles_its_run_for_workflow_prune(string $dialect): void
    {
        $this->boot($dialect);
        $id = $this->start('approve_refund', ['orderId' => 7], self::TASKS_AND_FORMS);
        $this->work();
        self::assertSame('input_required', $this->get($id)['status']);

        $this->now += 86_401;
        self::assertSame(1, $this->prune());
        $this->work();

        /** @var Workflows $workflows */
        $workflows = $this->app->get(Workflows::class);
        $status = $workflows->status("mcp-task:{$id}");
        self::assertNotNull($status);
        self::assertSame(WorkflowState::Failed, $status->state, 'the run settles instead of waiting forever');
        self::assertSame(WorkflowCancelled::class, $status->failureClass, 'as its cancellation, not as a replay short of its records');
        self::assertSame(['approve_refund before asking'], TaskToolRuns::$runs, 'the tool does not run again without its task');
        self::assertSame([], $this->errors);

        // Settled before the shortest age workflow:prune accepts.
        $this->link->execute('UPDATE kinetis_workflow_runs SET settled_at = settled_at - 10 WHERE id = ?', ["mcp-task:{$id}"]);
        /** @var WorkflowEngine $engine */
        $engine = $this->app->get(WorkflowEngine::class);
        self::assertSame(1, $engine->prune(5));

        foreach (['kinetis_workflow_runs' => 'id', 'kinetis_workflow_steps' => 'run_id', 'kinetis_workflow_signals' => 'run_id'] as $table => $column) {
            self::assertSame(0, $this->rows("SELECT COUNT(*) AS n FROM {$table} WHERE {$column} = ?", "mcp-task:{$id}"), $table);
        }
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_a_task_answers_only_the_caller_that_started_it(string $dialect): void
    {
        $this->boot($dialect, new TestUserResolver([1, 2]));
        $id = $this->start('build_report', ['rows' => 1], user: new TestUser(1));

        foreach (['tasks/get', 'tasks/cancel'] as $method) {
            foreach ([new TestUser(2), null] as $other) {
                $refused = $this->call($method, ['taskId' => $id], self::TASKS, $other);

                self::assertSame(-32602, $refused['error']['code'], $method);
                self::assertSame('Failed to retrieve task: Task not found', $refused['error']['message']);
            }
        }

        self::assertSame('working', $this->get($id, new TestUser(1))['status']);
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_a_task_runs_as_the_caller_that_started_it(string $dialect): void
    {
        $this->boot($dialect, new TestUserResolver([1]));
        $id = $this->start('whoami', [], user: new TestUser(1));
        $this->work();

        $task = $this->get($id, new TestUser(1));
        self::assertSame('completed', $task['status']);
        self::assertSame('{"user":1}', $task['result']['content'][0]['text']);
    }

    /**
     * @return iterable<string, array{'mysql'|'pgsql', bool}>
     */
    public static function unrestorableCallers(): iterable
    {
        foreach (self::dialects() as $name => [$dialect]) {
            yield "{$name}, no resolver bound" => [$dialect, false];
            yield "{$name}, the user is gone" => [$dialect, true];
        }
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('unrestorableCallers')]
    public function test_a_task_whose_caller_cannot_be_restored_fails_without_running_the_tool(string $dialect, bool $resolver): void
    {
        $this->boot($dialect, $resolver ? new TestUserResolver([]) : null);
        // A tool that needs no caller, so only the restore can stop it.
        $id = $this->start('build_report', ['rows' => 1], user: new TestUser(1));
        $this->work();

        $task = $this->get($id, new TestUser(1));
        self::assertSame('failed', $task['status']);
        self::assertSame(-32603, $task['error']['code']);
        self::assertSame([], TaskToolRuns::$runs, 'no tool code ran as anonymous or as anyone else');
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    private function boot(string $dialect, ?TaskUserResolver $resolver = null): void
    {
        $this->link = self::connect($dialect);
        self::migrate($this->link);
        $this->queue = new SqlQueue($this->link, 2);
        $errors = &$this->errors;
        $logger = new class ($errors) extends AbstractLogger {
            /** @param list<string> $errors */
            public function __construct(private array &$errors) {}

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                if ($level === 'error') {
                    $this->errors[] = (string) $message;
                }
            }
        };

        $config = new Config(['MCP_HTTP_PUBLIC' => 'true']);
        $registry = new McpRegistry();
        $registry->register(TaskTools::class);
        $registry->register(\Kinetis\McpTasks\Tests\Fixtures\WhoAmITool::class);

        $this->app = new AppScope();
        $this->app->instance(Config::class, $config);
        $this->app->instance(LoggerInterface::class, $logger);
        $this->app->instance('db.default', $this->link);
        $this->app->instance(QueueInterface::class, $this->queue);
        $this->app->instance(McpRegistry::class, $registry);
        $this->app->instance(WorkflowRegistry::class, WorkflowRegistry::fromArray(['workflows' => ['kinetis.mcp.task' => McpToolTask::class]]));

        new \Kinetis\Workflow\PackageBootstrap()->register($this->app, $config);
        new \Kinetis\McpTasks\PackageBootstrap()->register($this->app, $config);
        new \Kinetis\Mcp\PackageBootstrap()->register($this->app, $config);

        // The bootstrap's own store, with a clock the test moves.
        $this->app->instance(TaskStore::class, new TaskStore($this->link, $logger, 86_400, fn (): int => $this->now));

        if ($resolver !== null) {
            $this->app->instance(TaskUserResolver::class, $resolver);
        }

        $this->app->boot();
    }

    /**
     * Calls $tool with the extension, and returns the task's id.
     *
     * @param array<string, mixed> $arguments
     * @param array<string, mixed> $capabilities
     */
    private function start(string $tool, array $arguments, array $capabilities = self::TASKS, ?CurrentUserInterface $user = null): string
    {
        $result = $this->call('tools/call', ['name' => $tool, 'arguments' => $arguments], $capabilities, $user)['result'];
        self::assertSame('task', $result['resultType'], (string) json_encode($result));

        return $result['taskId'];
    }

    /**
     * @return array<string, mixed>
     */
    private function get(string $id, ?CurrentUserInterface $user = null): array
    {
        $response = $this->call('tasks/get', ['taskId' => $id], self::TASKS_AND_FORMS, $user);
        self::assertArrayHasKey('result', $response, (string) json_encode($response));

        return $response['result'];
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, mixed> $capabilities
     * @return array<string, mixed>
     */
    private function call(string $method, array $params, array $capabilities, ?CurrentUserInterface $user = null): array
    {
        $scope = $this->app->createRequestScope();

        if ($user !== null) {
            $scope->instance(CurrentUserInterface::class, $user);
        }

        try {
            /** @var McpServer $server */
            $server = $this->app->get(McpServer::class);
            $response = $server->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => new JsonObject([
                ...array_map(self::objects(...), $params),
                '_meta' => new JsonObject([
                    ProtocolContext::PROTOCOL_VERSION_KEY => '2026-07-28',
                    ProtocolContext::CLIENT_CAPABILITIES_KEY => self::objects($capabilities),
                ]),
            ])], null, $scope);
        } finally {
            $this->dispose($scope);
        }

        self::assertNotNull($response);

        return json_decode(json_encode($response, JSON_THROW_ON_ERROR), true);
    }

    private function dispose(RequestScope $scope): void
    {
        $scope->dispose();
    }

    /** Runs queued jobs until the queue is empty. */
    private function work(): void
    {
        $worker = new QueueWorker($this->app, $this->queue);

        for ($i = 0; $i < 50 && $worker->processNext(1, ['default']); $i++) {
            // One job per pass.
        }
    }

    private function prune(): int
    {
        /** @var WorkflowTaskRunner $runner */
        $runner = $this->app->get(WorkflowTaskRunner::class);

        return $runner->prune();
    }

    private function rows(string $sql, mixed ...$params): int
    {
        return (int) ($this->link->execute($sql, array_values($params))->fetchRow()['n'] ?? 0);
    }

    private static function objects(mixed $value): mixed
    {
        if (!\is_array($value)) {
            return $value;
        }

        return $value !== [] && array_is_list($value)
            ? array_map(self::objects(...), $value)
            : new JsonObject(array_map(self::objects(...), $value));
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    private static function connect(string $dialect): MysqlLink|PostgresLink
    {
        $prefix = $dialect === 'mysql' ? 'MYSQL' : 'POSTGRES';
        $host = getenv("{$prefix}_HOST");

        if ($host === false) {
            self::markTestSkipped("{$prefix}_HOST is not set; real-backend tests are environment-gated.");
        }

        return SqlConnectionFactory::create(new ConnectionDefinition(
            $dialect,
            $host,
            getenv("{$prefix}_DATABASE") ?: 'testdb',
            getenv("{$prefix}_USER") ?: 'testuser',
            getenv("{$prefix}_PASSWORD") ?: 'testpass',
            (int) (getenv("{$prefix}_PORT") ?: ($dialect === 'mysql' ? 3306 : 5432)),
            'native',
            new ConnectionOptions(maxConnections: 8),
        ));
    }

    /**
     * Recreates the workflow, queue and task tables from their shipped stubs.
     */
    private static function migrate(MysqlLink|PostgresLink $link): void
    {
        $dialect = $link instanceof MysqlLink ? 'mysql' : 'pgsql';

        foreach (['kinetis_mcp_tasks', 'kinetis_workflow_signals', 'kinetis_workflow_steps', 'kinetis_workflow_runs', 'kinetis_queue_jobs'] as $table) {
            $link->execute("DROP TABLE IF EXISTS {$table}");
        }

        $root = \dirname(__DIR__, 2);

        foreach ([
            "{$root}/vendor/kinetis/workflow/resources/migrations/create_kinetis_workflow_tables.{$dialect}.php.stub",
            "{$root}/vendor/kinetis/queue-sql/resources/migrations/create_kinetis_queue_jobs_table.{$dialect}.php.stub",
            "{$root}/resources/migrations/create_kinetis_mcp_tasks_table.{$dialect}.php.stub",
        ] as $stub) {
            /** @var Migration $migration */
            $migration = require $stub;
            $migration->up($link);
        }
    }
}
