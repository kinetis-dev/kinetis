<?php

declare(strict_types=1);

namespace Kinetis\McpProtocol;

use Closure;
use JsonException;
use Kinetis\McpProtocol\Exception\JsonRpcException;
use stdClass;
use Throwable;

/**
 * MCP over JSON-RPC 2.0, against one {@see McpApplication}, in both eras
 * on the same instance: revision `2026-07-28` (modern) and revision
 * `2025-06-18` (legacy). Transport-agnostic: {@see StdioLoop} feeds it one
 * line at a time and an HTTP controller feeds it one body at a time, and
 * both just encode whatever comes back.
 *
 * The era is chosen per message by {@see ProtocolContext}, never per
 * process or connection: a request whose `_meta` declares a protocol
 * version is modern, and everything else is legacy. Both
 * eras share one dispatch. A method that exists in one era only is
 * refused in the other as an unknown method; every other difference (the
 * `resultType`, caching and server-identity fields on a modern result, and
 * a modern resource not found being -32602 rather than -32002) is applied
 * once, after dispatch.
 *
 * Stateless. It holds immutable server metadata and the consumer
 * reference, and nothing else: no negotiated version, no session, no
 * client capabilities, no arguments, no progress token and no result
 * survive a call. That is what lets the same instance sit behind a
 * persistent stdio process and behind a stateless HTTP route at once. It
 * follows that legacy initialization ordering is not enforced: a legacy
 * client is required to initialize first, and a server that remembered
 * whether it had would answer differently over HTTP, where each request
 * stands alone.
 *
 * `initialize` always selects `2025-06-18`, whichever revision the client
 * asked for. The legacy negotiation rule is that a server answers with a
 * version it supports and the client decides whether to continue. A modern
 * request declaring a version this server does not implement is refused
 * with -32022 naming {@see SUPPORTED_VERSIONS}.
 *
 * A tool that ran and failed is an ordinary result carrying
 * `isError: true`, the MCP convention, so an agent sees "the tool ran and
 * refused" rather than a transport failure. Only a malformed request, an
 * unknown method, an unknown tool or resource name, or an unexpected
 * failure becomes a JSON-RPC error. An unexpected failure is contained
 * here as a generic -32603 whose message is fixed: a caught exception's
 * own text can carry SQL, a path or a credential, and a persistent stdio
 * process must not be crashed by one bad message either.
 *
 * Containment covers the response itself, not only the exceptions on the
 * way to it. Every envelope this returns (a dispatched result, a
 * protocol error, and a rejected envelope's own error alike) is checked
 * for encodability before it leaves, see {@see sendable()}, so nothing a
 * caller or a consumer supplies can hand a transport bytes that fail to
 * encode and end the process writing them.
 */
final readonly class McpServer implements MessageHandler
{
    /** The revision `initialize` selects. */
    public const string LEGACY_PROTOCOL_VERSION = '2025-06-18';

    /** The modern revision this server implements. */
    public const string MODERN_PROTOCOL_VERSION = '2026-07-28';

    /**
     * The versions a modern request may declare, which `server/discover`
     * advertises. The legacy revision is reachable only through
     * `initialize`, so it is not one of them.
     *
     * @var list<string>
     */
    public const array SUPPORTED_VERSIONS = [self::MODERN_PROTOCOL_VERSION];

    private const string SERVER_INFO_KEY = 'io.modelcontextprotocol/serverInfo';

    private const string SUBSCRIPTION_ID_KEY = 'io.modelcontextprotocol/subscriptionId';

    /** The extension identifier of the tasks extension. */
    public const string TASKS_EXTENSION = 'io.modelcontextprotocol/tasks';

    private const string LEGACY_INPUT_REQUIRED = 'This tool needs input from the user, which this server can ask for only '
        . 'from a client speaking MCP 2026-07-28.';

    public function __construct(
        private ServerInfo $serverInfo,
        private McpApplication $application,
    ) {}

    /**
     * @param array<string, mixed> $message
     * @param Closure(array<string, mixed>): void|null $emit
     * @param Closure(): bool|null $cancelled
     * @return array<string, mixed>|null
     */
    #[\Override]
    public function handle(
        array $message,
        ?Closure $emit = null,
        ?object $context = null,
        ?Closure $cancelled = null,
    ): ?array {
        // Defends this public array boundary itself rather than trusting
        // that a caller already decoded through JsonRpcCodec: the same
        // rules either way, so a message built directly gets identical
        // treatment to one off the wire.
        $validated = JsonRpcCodec::validate($message);

        if (array_key_exists('errorResponse', $validated)) {
            // Through the same guard as a dispatched response: a
            // structural failure echoes the id it could read, and a
            // caller building a message in PHP can supply one that is
            // itself unencodable.
            $rejectedId = JsonRpcCodec::objectGet($validated['errorResponse'], 'id');

            return $this->sendable(
                $validated['errorResponse'],
                JsonRpcCodec::isValidId($rejectedId) ? $rejectedId : null,
            );
        }

        if (array_key_exists('ignored', $validated)) {
            return null;
        }

        $message = $validated['message'];

        // No client notification asks this server for anything it can
        // act on. Legacy `initialized` and `roots/list_changed` change
        // nothing a stateless server holds, and progress concerns requests
        // this server never sends. A `cancelled` names a call this
        // stateless server cannot reach: over stdio, which dispatches one
        // message at a time, that call has already finished, which the
        // specification lets a server ignore, and over HTTP a modern
        // client cancels by closing the call's stream instead. So a
        // notification is answered with nothing and does nothing, which
        // is also what keeps a tool from being invoked for a message whose
        // caller could never read the result.
        if (!array_key_exists('id', $message)) {
            return null;
        }

        /** @var string|int $id validated above */
        $id = $message['id'];
        $method = $message['method'];
        $params = $message['params'] ?? new stdClass();
        $modern = ProtocolContext::isModern($message);

        try {
            $protocol = ProtocolContext::of($message);
            $result = match ($method) {
                'initialize' => $modern ? throw JsonRpcException::methodNotFound($method) : $this->initialize($params),
                'ping' => $modern ? throw JsonRpcException::methodNotFound($method) : new stdClass(),
                'server/discover' => $modern ? $this->discover() : throw JsonRpcException::methodNotFound($method),
                'subscriptions/listen' => $modern
                    ? $this->listen($id, $params, $emit)
                    : throw JsonRpcException::methodNotFound($method),
                'tools/list' => $this->listTools($params),
                'tools/call' => $this->callTool($params, $emit, $cancelled, $protocol, $context),
                'tasks/get', 'tasks/update', 'tasks/cancel' => $modern
                    ? $this->task($method, $params, $protocol, $context)
                    : throw JsonRpcException::methodNotFound($method),
                'resources/list' => $this->listResources($params),
                'resources/read' => $this->readResource($params, $context),
                default => throw JsonRpcException::methodNotFound($method),
            };
        } catch (JsonRpcException $e) {
            return $this->sendable(JsonRpcCodec::errorEnvelope($id, $modern ? $e->inModernEra() : $e), $id);
        } catch (Throwable) {
            // Contained, and the caught text discarded: a consumer that
            // wants diagnostics writes its own before letting an exception
            // reach this boundary.
            return $this->sendable(JsonRpcCodec::errorEnvelope($id, JsonRpcException::internalError()), $id);
        }

        return $this->sendable([
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => $modern ? $this->modernResult($method, $result) : $result,
        ], $id);
    }

    /**
     * The fields revision 2026-07-28 adds to every result: `resultType`,
     * the caching hints the listing and reading operations must carry, and
     * the server's identity in `_meta`.
     *
     * `ttlMs` is 0, so a client re-fetches whenever it needs the answer.
     * The tool and resource lists are the same for every caller, which is
     * what `public` claims; a resource's content may depend on who reads
     * it, so a read is `private`.
     *
     * @param array<string, mixed>|stdClass $result
     * @return array<string, mixed>
     */
    private function modernResult(string $method, array|stdClass $result): array
    {
        /** @var array<string, mixed> $result a result object's members */
        $result = (array) $result;
        $cacheScope = match ($method) {
            'server/discover', 'tools/list', 'resources/list' => 'public',
            'resources/read' => 'private',
            default => null,
        };
        /** @var array<string, mixed> $meta */
        $meta = (array) ($result['_meta'] ?? []);

        return [
            'resultType' => 'complete',
            ...$result,
            ...($cacheScope !== null ? ['ttlMs' => 0, 'cacheScope' => $cacheScope] : []),
            '_meta' => [
                ...$meta,
                self::SERVER_INFO_KEY => ['name' => $this->serverInfo->name, 'version' => $this->serverInfo->version],
            ],
        ];
    }

    /**
     * $response, or the generic internal error when it cannot be encoded.
     *
     * A consumer chooses the bytes in a tool result, a resource's text and
     * a `JsonRpcException`'s own message and data, and any of them can be
     * a string PHP accepts and JSON cannot, invalid UTF-8 most
     * obviously. Left to the transport, that becomes a `JsonException`
     * thrown while writing the frame, which ends a persistent stdio
     * process on one bad message and loses every message queued behind it.
     * So encodability is settled here, where the request id is still known
     * and a response can still be replaced.
     *
     * The replacement says only that the server failed: the bytes that
     * could not be encoded are the reason and never the payload. They are
     * not repaired either: substituting them would hand a client altered
     * content under a successful result, which is a worse answer than an
     * honest failure.
     *
     * The fallback to a null id covers the one case the generic error
     * cannot otherwise survive: an id is echoed verbatim, and a caller
     * building a message in PHP can supply one that is itself unencodable
     * (a decoded message never can, since JSON input is valid UTF-8 by
     * definition).
     *
     * $id is nullable because a rejected envelope often has no id worth
     * echoing, and that is the id such a response already carries.
     *
     * @param array<string, mixed> $response
     * @return array<string, mixed>
     */
    private function sendable(array $response, string|int|null $id): array
    {
        if (self::encodable($response)) {
            return $response;
        }

        $generic = JsonRpcCodec::errorEnvelope($id, JsonRpcException::internalError());

        return self::encodable($generic)
            ? $generic
            : JsonRpcCodec::errorEnvelope(null, JsonRpcException::internalError());
    }

    /**
     * @param array<string, mixed> $message
     */
    private static function encodable(array $message): bool
    {
        try {
            json_encode($message, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return false;
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    private function initialize(mixed $params): array
    {
        $version = JsonRpcCodec::objectGet($params, 'protocolVersion');

        if (!is_string($version) || $version === '') {
            throw JsonRpcException::invalidParams('The "protocolVersion" member must be a non-empty string.');
        }

        if (!JsonRpcCodec::isJsonObject(JsonRpcCodec::objectGet($params, 'capabilities'))) {
            throw JsonRpcException::invalidParams('The "capabilities" member is required and must be an object.');
        }

        $clientInfo = JsonRpcCodec::objectGet($params, 'clientInfo');

        if (!JsonRpcCodec::isJsonObject($clientInfo)) {
            throw JsonRpcException::invalidParams('The "clientInfo" member is required and must be an object.');
        }

        foreach (['name', 'version'] as $member) {
            $value = JsonRpcCodec::objectGet($clientInfo, $member);

            if (!is_string($value) || $value === '') {
                throw JsonRpcException::invalidParams(
                    "The \"clientInfo.{$member}\" member is required and must be a non-empty string.",
                );
            }
        }

        return [
            'protocolVersion' => self::LEGACY_PROTOCOL_VERSION,
            'capabilities' => $this->capabilities(false),
            'serverInfo' => ['name' => $this->serverInfo->name, 'version' => $this->serverInfo->version],
            ...$this->instructions(),
        ];
    }

    /**
     * Revision 2026-07-28's `server/discover`. The client's own `_meta`
     * has already been checked by {@see ProtocolContext::of()}, and the
     * server's identity is added with every other modern result's.
     *
     * @return array<string, mixed>
     */
    private function discover(): array
    {
        return [
            'supportedVersions' => self::SUPPORTED_VERSIONS,
            'capabilities' => $this->capabilities(true),
            ...$this->instructions(),
        ];
    }

    /**
     * Advertised from what the consumer actually publishes, so a server
     * offering only resources never invites a `tools/list`. Neither
     * `listChanged` nor `subscribe` is offered: the lists are fixed for
     * the life of the process and no change is ever notified. The tasks
     * extension is advertised to a modern client when the consumer serves
     * tasks; revision 2025-06-18 has no extensions.
     *
     * @return array<string, stdClass|array<string, stdClass>>|stdClass
     */
    private function capabilities(bool $modern): array|stdClass
    {
        $capabilities = [];

        if ($modern && $this->tasksEnabled()) {
            $capabilities['extensions'] = [self::TASKS_EXTENSION => new stdClass()];
        }

        if ($this->application->tools() !== []) {
            $capabilities['tools'] = new stdClass();
        }

        if ($this->application->resources() !== []) {
            $capabilities['resources'] = new stdClass();
        }

        return $capabilities === [] ? new stdClass() : $capabilities;
    }

    /**
     * @return array{instructions?: string}
     */
    private function instructions(): array
    {
        return $this->serverInfo->instructions !== null ? ['instructions' => $this->serverInfo->instructions] : [];
    }

    /**
     * Revision 2026-07-28's `subscriptions/listen`, honoring no
     * notification type: the acknowledgement grants an empty filter,
     * because no list or resource ever changes, and the subscription then
     * ends at once with its completion result. Both carry the request id
     * as the subscription id.
     *
     * The acknowledgement has to be the first message on the
     * subscription, so a transport that cannot carry a notification
     * cannot serve this method at all.
     *
     * @param Closure(array<string, mixed>): void|null $emit
     * @return array<string, mixed>
     */
    private function listen(string|int $id, mixed $params, ?Closure $emit): array
    {
        if ($emit === null) {
            throw JsonRpcException::methodNotFound('subscriptions/listen');
        }

        if (!JsonRpcCodec::isJsonObject(JsonRpcCodec::objectGet($params, 'notifications'))) {
            throw JsonRpcException::invalidParams('The "notifications" member is required and must be an object.');
        }

        $emit([
            'jsonrpc' => '2.0',
            'method' => 'notifications/subscriptions/acknowledged',
            'params' => [
                '_meta' => [self::SUBSCRIPTION_ID_KEY => $id],
                'notifications' => new stdClass(),
            ],
        ]);

        return ['_meta' => [self::SUBSCRIPTION_ID_KEY => $id]];
    }

    /**
     * @return array<string, mixed>
     */
    private function listTools(mixed $params): array
    {
        $this->rejectCursor($params);

        $tools = [];

        foreach ($this->application->tools() as $tool) {
            $tools[] = [
                'name' => $tool->name,
                'description' => $tool->description,
                // An empty schema array is a PHP list, which would encode
                // as `[]` where the protocol requires an object.
                'inputSchema' => $tool->inputSchema === [] ? new stdClass() : $tool->inputSchema,
                ...($tool->annotations !== null ? ['annotations' => [
                    'readOnlyHint' => $tool->annotations->readOnly,
                    'destructiveHint' => $tool->annotations->destructive,
                    'idempotentHint' => $tool->annotations->idempotent,
                    'openWorldHint' => $tool->annotations->openWorld,
                ]] : []),
            ];
        }

        return ['tools' => $tools];
    }

    /**
     * @return array<string, mixed>
     */
    private function listResources(mixed $params): array
    {
        $this->rejectCursor($params);

        $resources = [];

        foreach ($this->application->resources() as $resource) {
            $resources[] = [
                'uri' => $resource->uri,
                'name' => $resource->name,
                'description' => $resource->description,
                'mimeType' => $resource->mimeType,
            ];
        }

        return ['resources' => $resources];
    }

    /**
     * Both lists are returned whole and no `nextCursor` is ever issued, so
     * any cursor a client sends is one this server did not give it.
     */
    private function rejectCursor(mixed $params): void
    {
        if (JsonRpcCodec::objectHas($params, 'cursor')) {
            throw JsonRpcException::invalidParams('Unknown cursor: this server returns its whole list at once.');
        }
    }

    /**
     * @param Closure(array<string, mixed>): void|null $emit
     * @param Closure(): bool|null $cancelled
     * @return array<string, mixed>
     */
    private function callTool(
        mixed $params,
        ?Closure $emit,
        ?Closure $cancelled,
        ProtocolContext $protocol,
        ?object $context,
    ): array {
        $name = JsonRpcCodec::objectGet($params, 'name');

        if (!is_string($name) || $name === '') {
            throw JsonRpcException::invalidParams('The "name" member is required and must be a non-empty string.');
        }

        $arguments = new stdClass();

        if (JsonRpcCodec::objectHas($params, 'arguments')) {
            $arguments = JsonRpcCodec::objectGet($params, 'arguments');

            if (!JsonRpcCodec::isJsonObject($arguments)) {
                throw JsonRpcException::invalidParams('The "arguments" member must be an object.');
            }
        }

        $token = $this->progressToken($params);

        if ($protocol->modern) {
            $protocol = $protocol->withInput(self::inputResponses($params), self::requestState($params));
        }

        foreach ($this->application->tools() as $tool) {
            if ($tool->name !== $name) {
                continue;
            }

            /** @var stdClass $converted toObjectTree() returns an object for any value isJsonObject() admitted */
            $converted = JsonRpcCodec::toObjectTree($arguments);
            $result = $this->application->callTool(
                $name,
                $converted,
                new ProgressEmitter($token === null ? null : $emit, $token, $cancelled),
                $protocol,
                $context,
            );

            return self::toolCallWire($result, $protocol);
        }

        throw JsonRpcException::invalidParams("Unknown tool: \"{$name}\".");
    }

    /**
     * A tool's outcome as the `tools/call` response carries it.
     *
     * @return array<string, mixed>
     */
    private static function toolCallWire(ToolResult|InputRequiredResult|Task $result, ProtocolContext $protocol): array
    {
        if ($result instanceof InputRequiredResult) {
            return self::inputRequired($result, $protocol);
        }

        if ($result instanceof Task) {
            // The extension forbids a task handle to a client that did
            // not declare it on this request.
            if (!$protocol->supportsTasks()) {
                throw self::missingTasksCapability();
            }

            return ['resultType' => 'task', ...self::taskWire($result, false)];
        }

        return self::toolResultWire($result);
    }

    /**
     * A tool result as `tools/call` and a completed task carry it.
     *
     * @return array<string, mixed>
     */
    private static function toolResultWire(ToolResult $result): array
    {
        return [
            'content' => [['type' => 'text', 'text' => $result->text]],
            'isError' => $result->isError,
            // Cast because an empty document is a PHP list, which would
            // encode as `[]` where the protocol requires an object; the
            // text block stays for clients that read no structured output.
            ...($result->structuredContent !== null
                ? ['structuredContent' => (object) $result->structuredContent]
                : []),
        ];
    }

    private function tasksEnabled(): bool
    {
        return $this->application instanceof McpTasks && $this->application->tasksEnabled();
    }

    /**
     * `tasks/get`, `tasks/update` and `tasks/cancel`. Unknown methods when
     * the consumer serves no tasks; -32021 for a request that does not
     * declare the extension, which the extension requires of all three.
     *
     * A task waiting for input is shown to a client only when this request
     * declares form elicitation, since its requests are elicitations.
     *
     * @return array<string, mixed>
     */
    private function task(string $method, mixed $params, ProtocolContext $protocol, ?object $context): array
    {
        $tasks = $this->application;

        if (!$tasks instanceof McpTasks || !$tasks->tasksEnabled()) {
            throw JsonRpcException::methodNotFound($method);
        }

        if (!$protocol->supportsTasks()) {
            throw self::missingTasksCapability();
        }

        $taskId = JsonRpcCodec::objectGet($params, 'taskId');

        if (!is_string($taskId) || $taskId === '') {
            throw JsonRpcException::invalidParams('The "taskId" member is required and must be a non-empty string.');
        }

        if ($method === 'tasks/cancel') {
            $tasks->cancelTask($taskId, $protocol, $context);

            return [];
        }

        if ($method === 'tasks/update') {
            $responses = JsonRpcCodec::objectGet($params, 'inputResponses');

            if (!JsonRpcCodec::isJsonObject($responses)) {
                throw JsonRpcException::invalidParams('The "inputResponses" member is required and must be an object.');
            }

            /** @var stdClass $converted toObjectTree() returns an object for any value isJsonObject() admitted */
            $converted = JsonRpcCodec::toObjectTree($responses);
            $tasks->updateTask($taskId, $converted, $protocol, $context);

            return [];
        }

        $task = $tasks->getTask($taskId, $protocol, $context);

        if ($task->status === TaskStatus::InputRequired && !$protocol->supportsFormElicitation()) {
            throw JsonRpcException::missingRequiredClientCapability(['elicitation' => ['form' => new stdClass()]]);
        }

        return self::taskWire($task, true);
    }

    /**
     * The -32021 for a request that needs the tasks extension:
     * `data.requiredCapabilities.extensions` names it. Public so an
     * application refusing a tool that runs only as a task answers the
     * same way.
     */
    public static function missingTasksCapability(): JsonRpcException
    {
        return JsonRpcException::missingRequiredClientCapability(['extensions' => [self::TASKS_EXTENSION => new stdClass()]]);
    }

    /**
     * A task as the extension carries it: the common members, and with
     * $detailed the status's own detail, which `tasks/get` answers and a
     * newly created task's handle does not. Times are ISO 8601 in UTC.
     *
     * @return array<string, mixed>
     */
    private static function taskWire(Task $task, bool $detailed): array
    {
        $wire = [
            'taskId' => $task->taskId,
            'status' => $task->status->value,
            ...($task->statusMessage !== null ? ['statusMessage' => $task->statusMessage] : []),
            'createdAt' => self::isoTime($task->createdAt),
            'lastUpdatedAt' => self::isoTime($task->lastUpdatedAt),
            'ttlMs' => $task->ttlMs,
            ...($task->pollIntervalMs !== null ? ['pollIntervalMs' => $task->pollIntervalMs] : []),
        ];

        if (!$detailed) {
            return $wire;
        }

        return match ($task->status) {
            TaskStatus::InputRequired => [...$wire, 'inputRequests' => array_map(
                static fn (ElicitationRequest $request): array => $request->toWire(),
                $task->inputRequests,
            )],
            TaskStatus::Completed => [...$wire, 'result' => self::toolResultWire($task->result ?? ToolResult::text(''))],
            TaskStatus::Failed => [...$wire, 'error' => JsonRpcCodec::errorEnvelope(null, $task->error ?? JsonRpcException::internalError())['error']],
            default => $wire,
        };
    }

    private static function isoTime(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s\\Z');
    }

    /**
     * An input-required outcome as the call's era can carry it.
     *
     * A modern client is asked only for what it declared it can answer:
     * without the form `elicitation` capability the call is refused with
     * -32021 naming it, rather than sent a request the client cannot
     * fulfil. A legacy client cannot be asked at all, because revision
     * 2025-06-18 asks through a server-to-client request that needs a
     * session, and this server keeps none. The call then ends as an
     * error result, which is what the model reads, saying why.
     *
     * @return array<string, mixed>
     */
    private static function inputRequired(InputRequiredResult $result, ProtocolContext $protocol): array
    {
        if (!$protocol->modern) {
            return [
                'content' => [['type' => 'text', 'text' => self::LEGACY_INPUT_REQUIRED]],
                'isError' => true,
            ];
        }

        if (!$protocol->supportsFormElicitation()) {
            throw JsonRpcException::missingRequiredClientCapability(['elicitation' => ['form' => new stdClass()]]);
        }

        return [
            'resultType' => 'input_required',
            'inputRequests' => array_map(
                static fn (ElicitationRequest $request): array => $request->toWire(),
                $result->inputRequests,
            ),
            ...($result->requestState !== null ? ['requestState' => $result->requestState] : []),
        ];
    }

    /**
     * A retry's `inputResponses`, or null on a call that carries none.
     */
    private static function inputResponses(mixed $params): ?stdClass
    {
        if (!JsonRpcCodec::objectHas($params, 'inputResponses')) {
            return null;
        }

        $responses = JsonRpcCodec::objectGet($params, 'inputResponses');

        if (!JsonRpcCodec::isJsonObject($responses)) {
            throw JsonRpcException::invalidParams('The "inputResponses" member must be an object.');
        }

        /** @var stdClass */
        return JsonRpcCodec::toObjectTree($responses);
    }

    /**
     * A retry's `requestState`, exactly as sent, or null on a call that
     * carries none.
     */
    private static function requestState(mixed $params): ?string
    {
        if (!JsonRpcCodec::objectHas($params, 'requestState')) {
            return null;
        }

        $state = JsonRpcCodec::objectGet($params, 'requestState');

        if (!is_string($state)) {
            throw JsonRpcException::invalidParams('The "requestState" member must be a string.');
        }

        return $state;
    }

    /**
     * The call's own progress token, or null when it asked for no
     * progress. A present token of the wrong type is rejected rather than
     * silently disabling progress: a client that explicitly asked for it
     * cannot otherwise tell quiet non-reporting from a tool that never
     * reports.
     */
    private function progressToken(mixed $params): int|string|null
    {
        if (!JsonRpcCodec::objectHas($params, '_meta')) {
            return null;
        }

        $meta = JsonRpcCodec::objectGet($params, '_meta');

        if (!JsonRpcCodec::isJsonObject($meta)) {
            throw JsonRpcException::invalidParams('The "_meta" member must be an object.');
        }

        if (!JsonRpcCodec::objectHas($meta, 'progressToken')) {
            return null;
        }

        $token = JsonRpcCodec::objectGet($meta, 'progressToken');

        if (!is_string($token) && !is_int($token)) {
            throw JsonRpcException::invalidParams('The "progressToken" member must be a string or an integer.');
        }

        return $token;
    }

    /**
     * @return array<string, mixed>
     */
    private function readResource(mixed $params, ?object $context): array
    {
        $uri = JsonRpcCodec::objectGet($params, 'uri');

        if (!is_string($uri) || $uri === '') {
            throw JsonRpcException::invalidParams('The "uri" member is required and must be a non-empty string.');
        }

        foreach ($this->application->resources() as $resource) {
            if ($resource->uri !== $uri) {
                continue;
            }

            $result = $this->application->readResource($uri, $context);

            return ['contents' => [[
                'uri' => $result->uri,
                'mimeType' => $result->mimeType,
                'text' => $result->text,
            ]]];
        }

        throw JsonRpcException::resourceNotFound($uri);
    }
}
