<?php

declare(strict_types=1);

namespace Kinetis\McpProtocol\Tests;

use DateTimeImmutable;
use InvalidArgumentException;
use Kinetis\McpProtocol\JsonObject;
use Kinetis\McpProtocol\McpServer;
use Kinetis\McpProtocol\ProtocolContext;
use Kinetis\McpProtocol\ServerInfo;
use Kinetis\McpProtocol\Task;
use Kinetis\McpProtocol\TaskStatus;
use Kinetis\McpProtocol\Tests\Fixtures\ProbeApplication;
use Kinetis\McpProtocol\Tests\Fixtures\TaskProbeApplication;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The `io.modelcontextprotocol/tasks` extension's wire: the task handle a
 * tools/call answers, tasks/get, tasks/update and tasks/cancel, and the
 * capability every one of them requires.
 */
final class TasksTest extends TestCase
{
    private const array TASKS = ['extensions' => ['io.modelcontextprotocol/tasks' => []]];

    private const array TASKS_AND_FORMS = [
        'extensions' => ['io.modelcontextprotocol/tasks' => []],
        'elicitation' => ['form' => []],
    ];

    public function test_discovery_advertises_the_extension_only_when_tasks_are_served(): void
    {
        $served = self::frame(new TaskProbeApplication(), 'server/discover');
        $unserved = self::frame(new TaskProbeApplication(enabled: false), 'server/discover');
        $legacy = json_encode(self::server(new TaskProbeApplication())->handle([
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => new JsonObject([
                'protocolVersion' => '2025-06-18',
                'capabilities' => new JsonObject(),
                'clientInfo' => new JsonObject(['name' => 'probe', 'version' => '1']),
            ]),
        ]), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        self::assertStringContainsString('"capabilities":{"extensions":{"io.modelcontextprotocol/tasks":{}},"tools":{}}', $served);
        self::assertStringNotContainsString('extensions', $unserved);
        self::assertStringNotContainsString('extensions', $legacy);
    }

    public function test_a_call_answered_with_a_task_carries_its_handle_and_no_detail(): void
    {
        $response = self::call(new TaskProbeApplication(), 'tools/call', ['name' => 'long'], self::TASKS);

        self::assertSame([
            'resultType' => 'task',
            'taskId' => 'working',
            'status' => 'working',
            'createdAt' => '2026-12-28T08:00:00Z',
            'lastUpdatedAt' => '2026-12-28T08:05:00Z',
            'ttlMs' => 3_900_000,
            '_meta' => ['io.modelcontextprotocol/serverInfo' => ['name' => 'probe', 'version' => '1.0.0']],
        ], $response['result']);
    }

    public function test_a_task_handle_is_never_sent_to_a_client_that_did_not_declare_the_extension(): void
    {
        $response = self::call(new TaskProbeApplication(), 'tools/call', ['name' => 'long']);

        self::assertSame(-32021, $response['error']['code']);
        self::assertSame(['requiredCapabilities' => ['extensions' => ['io.modelcontextprotocol/tasks' => []]]], $response['error']['data']);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function details(): iterable
    {
        yield 'working' => ['working', []];
        yield 'input_required' => ['input_required', ['inputRequests' => ['approve' => [
            'method' => 'elicitation/create',
            'params' => ['mode' => 'form', 'message' => 'Proceed?', 'requestedSchema' => ['type' => 'object', 'properties' => []]],
        ]]]];
        yield 'completed' => ['completed', ['result' => ['content' => [['type' => 'text', 'text' => 'Refused.']], 'isError' => true]]];
        yield 'failed' => ['failed', ['statusMessage' => 'Tool execution failed.', 'error' => ['code' => -32603, 'message' => 'Internal error.']]];
        yield 'cancelled' => ['cancelled', []];
    }

    /**
     * @param array<string, mixed> $detail
     */
    #[DataProvider('details')]
    public function test_get_answers_the_task_with_its_status_detail(string $status, array $detail): void
    {
        $result = self::call(new TaskProbeApplication(), 'tasks/get', ['taskId' => $status], self::TASKS_AND_FORMS)['result'];

        self::assertSame('complete', $result['resultType']);
        self::assertSame($status, $result['status']);
        self::assertSame($status, $result['taskId']);

        foreach ($detail as $member => $value) {
            self::assertSame($value, $result[$member]);
        }

        foreach (array_diff(['inputRequests', 'result', 'error'], array_keys($detail)) as $absent) {
            self::assertArrayNotHasKey($absent, $result);
        }
    }

    public function test_a_task_waiting_for_input_is_shown_only_to_a_client_declaring_form_elicitation(): void
    {
        $response = self::call(new TaskProbeApplication(), 'tasks/get', ['taskId' => 'input_required'], self::TASKS);

        self::assertSame(-32021, $response['error']['code']);
        self::assertSame(['requiredCapabilities' => ['elicitation' => ['form' => []]]], $response['error']['data']);
    }

    public function test_update_and_cancel_reach_the_consumer_and_answer_an_empty_result(): void
    {
        $application = new TaskProbeApplication();

        $update = self::call($application, 'tasks/update', [
            'taskId' => 'input_required',
            'inputResponses' => new JsonObject(['approve' => new JsonObject(['action' => 'accept'])]),
        ], self::TASKS);
        $cancel = self::call($application, 'tasks/cancel', ['taskId' => 'working'], self::TASKS);

        foreach ([$update, $cancel] as $response) {
            self::assertSame('complete', $response['result']['resultType']);
            self::assertSame(['resultType', '_meta'], array_keys($response['result']));
        }

        self::assertSame('{"approve":{"action":"accept"}}', json_encode($application->updates[0][1], JSON_THROW_ON_ERROR));
        self::assertSame(['working'], $application->cancellations);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function taskMethods(): iterable
    {
        yield 'tasks/get' => ['tasks/get', ['taskId' => 'working']];
        yield 'tasks/update' => ['tasks/update', ['taskId' => 'working', 'inputResponses' => new JsonObject()]];
        yield 'tasks/cancel' => ['tasks/cancel', ['taskId' => 'working']];
    }

    /**
     * @param array<string, mixed> $params
     */
    #[DataProvider('taskMethods')]
    public function test_every_task_method_requires_the_extension(string $method, array $params): void
    {
        $response = self::call(new TaskProbeApplication(), $method, $params);

        self::assertSame(-32021, $response['error']['code']);
        self::assertSame(['requiredCapabilities' => ['extensions' => ['io.modelcontextprotocol/tasks' => []]]], $response['error']['data']);
    }

    /**
     * @param array<string, mixed> $params
     */
    #[DataProvider('taskMethods')]
    public function test_task_methods_are_unknown_where_no_task_is_served(string $method, array $params): void
    {
        foreach ([new TaskProbeApplication(enabled: false), new ProbeApplication()] as $application) {
            self::assertSame(-32601, self::call($application, $method, $params, self::TASKS)['error']['code']);
        }

        $legacy = self::server(new TaskProbeApplication())->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => new JsonObject($params)]);
        self::assertNotNull($legacy);
        self::assertSame(-32601, $legacy['error']['code']);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function invalidParams(): iterable
    {
        yield 'no taskId' => ['tasks/get', []];
        yield 'a taskId that is not a string' => ['tasks/cancel', ['taskId' => 7]];
        yield 'an unknown taskId' => ['tasks/get', ['taskId' => 'nonexistent']];
        yield 'no inputResponses' => ['tasks/update', ['taskId' => 'working']];
        yield 'inputResponses that are a list' => ['tasks/update', ['taskId' => 'working', 'inputResponses' => ['a']]];
        yield 'an update of an unknown task' => ['tasks/update', ['taskId' => 'nonexistent', 'inputResponses' => new JsonObject()]];
    }

    /**
     * @param array<string, mixed> $params
     */
    #[DataProvider('invalidParams')]
    public function test_a_missing_malformed_or_unknown_task_id_is_invalid_params(string $method, array $params): void
    {
        self::assertSame(-32602, self::call(new TaskProbeApplication(), $method, $params, self::TASKS)['error']['code']);
    }

    public function test_a_task_carries_exactly_its_status_detail(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Task('t', TaskStatus::Working, new DateTimeImmutable(), new DateTimeImmutable(), null, result: \Kinetis\McpProtocol\ToolResult::text('x'));
    }

    private static function server(object $application): McpServer
    {
        return new McpServer(new ServerInfo('probe', '1.0.0'), $application);
    }

    private static function frame(object $application, string $method): string
    {
        return json_encode(self::server($application)->handle(self::message($method, [], [])), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, mixed> $capabilities
     * @return array<string, mixed>
     */
    private static function call(object $application, string $method, array $params, array $capabilities = []): array
    {
        $response = self::server($application)->handle(self::message($method, $params, $capabilities));
        self::assertNotNull($response);

        return json_decode(json_encode($response, JSON_THROW_ON_ERROR), true);
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, mixed> $capabilities
     * @return array<string, mixed>
     */
    private static function message(string $method, array $params, array $capabilities): array
    {
        return ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => new JsonObject([
            ...$params,
            '_meta' => new JsonObject([
                ProtocolContext::PROTOCOL_VERSION_KEY => '2026-07-28',
                ProtocolContext::CLIENT_CAPABILITIES_KEY => self::objects($capabilities),
            ]),
        ])];
    }

    private static function objects(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        return $value !== [] && array_is_list($value)
            ? array_map(self::objects(...), $value)
            : new JsonObject(array_map(self::objects(...), $value));
    }
}
