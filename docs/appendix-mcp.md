# Appendix: MCP Reference

The contracts behind {doc}`mcp`: the two protocol revisions and their
request grammar, Streamable HTTP and its status codes, the error catalogue,
progress streaming, the `mcp` middleware group, request scope and
disposal, and argument binding. For the task-first path (tools,
resources, stdio and HTTP setup) see {doc}`mcp`.

## Ownership

`kinetis/mcp-protocol` owns the wire: JSON-RPC 2.0 envelopes, both MCP
revisions, typed tool and resource descriptions, progress notifications,
cooperative cancellation, and the checked newline-delimited stdio loop. `kinetis/mcp` owns
everything Kinetis-specific around it (the attributes, discovery and
registry, schema generation, hydration and validation, telemetry,
middleware, request scopes, the `/mcp` route and the package bootstrap)
and adapts them to that wire through `Kinetis\Mcp\KinetisMcpApplication`.
`kinetis/mcp-docs` and `kinetis/orbitron` are the other two consumers of
the same protocol package, and Orbitron composes `kinetis/mcp-docs` to
publish its resources and its page-window and page-search tools too; neither depends on `kinetis/mcp`, whose
installation would register a bootstrap and a discovery plugin in the
consumer application.

(protocol-revision)=
## Protocol revisions

`Kinetis\McpProtocol\McpServer` implements MCP `2026-07-28` (modern) and
`2025-06-18` (legacy) on the same instance, and
`Kinetis\McpProtocol\ProtocolContext` chooses between them for every
message on its own. A message whose `params._meta` carries
`io.modelcontextprotocol/protocolVersion` is modern; every other message
is legacy. Nothing is remembered from one message to the next, so a
single stdio process or HTTP endpoint serves both kinds of client at
once.

The two eras share one dispatch:

| Method | Modern | Legacy |
|---|---|---|
| `server/discover` | yes | `-32601` |
| `subscriptions/listen` | yes, reduced (below) | `-32601` |
| `initialize`, `ping` | `-32601` | yes |
| `tools/list`, `tools/call`, `resources/list`, `resources/read` | yes | yes |
| `tasks/get`, `tasks/update`, `tasks/cancel` | with a task runner (see "Tasks") | `-32601` |

Any other request method is `-32601` in both eras, `logging/setLevel`
and `resources/subscribe` included. `tools/list` and `resources/list`
return the whole list and issue no `nextCursor`, so a `cursor` a client
sends is one this server never gave it and is `-32602`.

### Modern requests

Every modern request declares its version and its client capabilities
in `_meta`:

```{code-block} json
{"jsonrpc": "2.0", "id": 1, "method": "server/discover", "params": {"_meta": {"io.modelcontextprotocol/protocolVersion": "2026-07-28", "io.modelcontextprotocol/clientCapabilities": {}}}}
```

The version must be a non-empty string and the capabilities an object;
anything else is `-32602`. The version is checked first, and one other
than `2026-07-28` is refused with `-32022`, whose `data` names the
versions this server supports and echoes the one requested:

```{code-block} json
{"jsonrpc": "2.0", "id": 1, "error": {"code": -32022, "message": "Unsupported protocol version.", "data": {"supported": ["2026-07-28"], "requested": "1900-01-01"}}}
```

The legacy version is not one of them: `2025-06-18` is reachable only
through `initialize`. The capabilities hold for that one request and
reach `McpApplication::callTool()` in its `ProtocolContext`; none is ever
inferred from an earlier request. A consumer whose tool needs a
capability the request did not declare throws
`JsonRpcException::missingRequiredClientCapability()`, which answers
`-32021` with `data.requiredCapabilities` in the `ClientCapabilities`
shape, for example `{"elicitation": {"form": {}}}`. In `kinetis/mcp` that
is a tool asking the user without the client declaring form elicitation
(see "Elicitation").

`server/discover` answers:

```{code-block} json
{"jsonrpc": "2.0", "id": 1, "result": {"resultType": "complete", "supportedVersions": ["2026-07-28"], "capabilities": {"tools": {}, "resources": {}}, "ttlMs": 0, "cacheScope": "public", "_meta": {"io.modelcontextprotocol/serverInfo": {"name": "Kinetis", "version": "1.13.0"}}}}
```

Every modern result carries `resultType: "complete"` and the server's
identity under `_meta["io.modelcontextprotocol/serverInfo"]`. Discovery,
`tools/list`, `resources/list` and `resources/read` also carry the
caching hints `ttlMs` and `cacheScope`:

| Result | `ttlMs` | `cacheScope` |
|---|---|---|
| `server/discover`, `tools/list`, `resources/list` | `0` | `public`: the lists are the application's registry, the same for every caller |
| `resources/read` | `0` | `private`: a resource's content may depend on the caller |

`ttlMs: 0` tells a client to re-fetch whenever it needs the answer. No
attribute changes either hint.

A modern `resources/read` naming a URI the consumer does not publish is
`-32602` with `error.data.uri`; the legacy era keeps `-32002`.

`subscriptions/listen` grants no notification type. The tool and
resource lists are fixed while the application runs, so no change is
ever notified, and neither `listChanged` nor `subscribe` is advertised.
The server acknowledges an empty filter, then ends the subscription with
its completion result, both carrying the request id as the subscription
id:

```{code-block} json
{"jsonrpc": "2.0", "method": "notifications/subscriptions/acknowledged", "params": {"_meta": {"io.modelcontextprotocol/subscriptionId": 7}, "notifications": {}}}
```

```{code-block} json
{"jsonrpc": "2.0", "id": 7, "result": {"resultType": "complete", "_meta": {"io.modelcontextprotocol/subscriptionId": 7, "io.modelcontextprotocol/serverInfo": {"name": "Kinetis", "version": "1.13.0"}}}}
```

The request's `notifications` filter must be an object, or the request is
`-32602`. Over HTTP both messages travel on the request's event stream;
over stdio they are two lines. An embedder calling `McpServer::handle()`
without an emit callback cannot carry the acknowledgement, so it gets
`-32601`.

### Legacy requests

A legacy session opens with the lifecycle handshake:

```{code-block} json
{"jsonrpc": "2.0", "id": 1, "method": "initialize", "params": {"protocolVersion": "2025-06-18", "capabilities": {}, "clientInfo": {"name": "claude-code", "version": "2.1.273"}}}
```

`protocolVersion` must be a non-empty string, `capabilities` an object,
and `clientInfo` an object with non-empty string `name` and `version`;
anything else is `-32602`. The answer always selects `2025-06-18`,
whatever the client asked for: the legacy rule is that a server responds
with a version it supports and the client decides whether to continue. A
repeat `initialize` returns the identical result: the server keeps no
negotiated state. The capabilities a legacy client declares are not kept
either, so a legacy call's `ProtocolContext` carries none.

```{code-block} json
{"jsonrpc": "2.0", "id": 1, "result": {"protocolVersion": "2025-06-18", "capabilities": {"tools": {}, "resources": {}}, "serverInfo": {"name": "Kinetis", "version": "1.10.3"}}}
```

A legacy result carries none of the modern members: no `resultType`, no
caching hints and no `_meta`. An `initialize` that declares the modern
version in `_meta` is a modern request, so it is `-32601`.

### Both eras

`serverInfo.version` is the version Composer records for the installed
`kinetis/mcp` package.

`capabilities` carries `tools` only when the application registered at
least one tool, and `resources` only when it registered at least one
resource, so a server never invites a call it cannot answer.
`instructions` is present only when the consumer supplied it: `kinetis/mcp`
supplies none.

Notifications are never answered and never dispatch anything.
`notifications/initialized` is a no-op, and every other valid
notification is suppressed, including a `tools/call` without an `id`,
which runs no tool. A `notifications/cancelled` is ignored: over stdio,
which handles one message at a time, the call it names has already been
answered, and over HTTP a modern client cancels by closing the call's
stream instead (see "Cancellation"). A structurally valid *response*
message (an `id` plus exactly one of `result` and `error`, and no
`method`) is ignored too: this server sends no requests, so there is
nothing it could be a response to.

Legacy initialization ordering is not enforced. A legacy client is
required to initialize first, but the same stateless server sits behind
the HTTP route, where each request stands alone, so an otherwise valid
`tools/list` before `initialize` is answered rather than refused.

## Streamable HTTP

`POST /mcp` carries one JSON-RPC message, and the controller classifies
it before anything else. A message is modern when its `_meta` declares a
protocol version or its `MCP-Protocol-Version` header is `2026-07-28`;
the second case is a modern client that left the version out of its
body, which is `400` with `-32602`.

### Modern headers

A modern request mirrors its body in three headers, matched by
case-insensitive name and compared by exact value:

| Header | Must equal | Required on |
|---|---|---|
| `MCP-Protocol-Version` | `_meta["io.modelcontextprotocol/protocolVersion"]` | every request |
| `Mcp-Method` | `method` | every request |
| `Mcp-Name` | `params.name` (`tools/call`), `params.uri` (`resources/read`) or `params.taskId` (`tasks/*`) | `tools/call`, `resources/read`, `tasks/get`, `tasks/update`, `tasks/cancel` |

```{code-block} text
POST /mcp HTTP/1.1
Content-Type: application/json
MCP-Protocol-Version: 2026-07-28
Mcp-Method: tools/call
Mcp-Name: get_weather

{"jsonrpc": "2.0", "id": 1, "method": "tools/call", "params": {"name": "get_weather", "arguments": {"city": "Berlin"}, "_meta": {"io.modelcontextprotocol/protocolVersion": "2026-07-28", "io.modelcontextprotocol/clientCapabilities": {}}}}
```

An `Mcp-Name` of the form `=?base64?…?=` is decoded before the
comparison, which is how a client carries a name or URI that is not
plain ASCII; a plain value must be visible ASCII, space or tab. A missing
header, a value that differs from the body, and base64 that does not
decode are all `400` with `-32020`. The headers are checked before the
body's own `_meta`, so a request whose header and body name two
different versions is `-32020` even when the body's version is
unsupported. A modern notification is accepted without any header
check, since the revision defines none for one.

### Legacy header

A legacy message carries `MCP-Protocol-Version` as its only protocol
header:

```{code-block} text
POST /mcp HTTP/1.1
Content-Type: application/json
MCP-Protocol-Version: 2025-06-18

{"jsonrpc": "2.0", "id": 1, "method": "tools/call", "params": {"name": "get_weather", "arguments": {"city": "Berlin"}}}
```

`initialize` may arrive without the header, because it is what
establishes the version. Every later message must carry it and must
carry exactly `2025-06-18`. A missing header on a later message means the
specification's `2025-03-26` fallback, which this server does not
implement, so it is `400` rather than assumed; an unsupported or
malformed value is `400` too. Nothing is remembered between requests, so
an earlier `initialize` never excuses a missing header on a later one.
`Mcp-Method` and `Mcp-Name` are not part of this revision and are
ignored.

### Sessions and other methods

Neither era has a session here: no `Mcp-Session-Id` is ever sent, and
none is ever read. `GET /mcp` and `DELETE /mcp` answer the router's own
`405` with `Allow: POST`. A legacy GET opens a server-initiated stream
and a legacy DELETE terminates a session; this server implements
neither, and revision `2026-07-28` removed both.

## HTTP status codes

| Outcome | Status | Body |
|---|---|---|
| A JSON-RPC result | `200` | JSON-RPC response |
| A legacy JSON-RPC error after a valid envelope | `200` | JSON-RPC error |
| A modern JSON-RPC error not listed below, such as an unknown tool or a resource not found | `200` | JSON-RPC error |
| Malformed JSON or a malformed envelope (`-32700`, `-32600`, `-32602` on `params`) | `400` | JSON-RPC error |
| A missing, unsupported or malformed legacy `MCP-Protocol-Version` | `400` | JSON-RPC `-32600` naming the supported revision |
| A missing or mismatched modern header (`-32020`), malformed modern `_meta` (`-32602`), an unsupported modern version (`-32022`) or a missing client capability (`-32021`) | `400` | JSON-RPC error |
| A modern request for a method this server does not implement (`-32601`) | `404` | JSON-RPC error |
| A `tools/call` request with a well-formed `_meta.progressToken`, or a modern `subscriptions/listen` | `200` | `text/event-stream`; an error arrives in the final event |
| A notification, or a client response message | `202` | none |
| An `Origin` not listed in `MCP_ALLOWED_ORIGINS` | `403` | `{"error": "Origin \"…\" is not allowed to access this MCP endpoint."}` |
| No `CurrentUserInterface` and `MCP_HTTP_PUBLIC` not true | `401` | `{"error": "Unauthenticated."}` |
| A body over the request body limit | `413` | the framework's error body |
| `GET` or `DELETE` | `405` | the framework's error body, with `Allow: POST` |

A legacy request whose envelope was understood carries its outcome in
the JSON-RPC envelope rather than in the status: an unknown method, an
unknown tool name and a failed parameter check are all `200`. The modern
revision assigns statuses of its own to header, `_meta`, version and
capability refusals and to an unknown method. The first three are
settled before a stream can open, since an event stream commits to
`200`; a `-32021` raised by a tool that is already streaming arrives in
the final event.

A `401` produced by an authentication middleware in the group, such as
`BearerAuthMiddleware`'s, is that middleware's own response and runs
before the guard.

## Malformed requests

Every message (over HTTP, over stdio, or handed to
`McpServer::handle()` directly) passes the same structural validation in
`Kinetis\McpProtocol\JsonRpcCodec` before `method` is dispatched.
Invalid JSON is `-32700 Parse error` under `id: null`. Valid JSON that is
not a well-formed message is `-32600 Invalid Request`: a missing or wrong
`jsonrpc`, a missing or empty `method`, an `id` outside string and
integer, or a top-level JSON array. Batching is part of neither
revision, so an array body is rejected outright.

Neither revision admits a null request id, so `{"id": null}` is an
invalid request rather than a request whose id is null. A boolean, a float or a
structured `id` is refused the same way, and the error answers under
`id: null` because there was nothing valid to echo.

Only a structurally valid message without `id` is a notification, and it
gets no response. A structurally invalid message still gets an error,
because the envelope is exactly the thing that would have told us it was
a notification. Over HTTP a malformed body therefore never becomes
`202`: a `202` always means a genuine notification or a client response
message.

`params`, `_meta` and `tools/call`'s `arguments` are named objects. A
present value that is a JSON array, a scalar or `null` is `-32602`; only
omitting the field means "none given". `{}` and `[]` are different on the
wire and get the responses their shapes mean. A present
`_meta.progressToken` that is not a string or an integer is also
`-32602`, rather than silently disabling progress. A notification whose
own `params` are malformed is neither answered nor dispatched.

`tools/call`'s `name` and `resources/read`'s `uri` are required non-empty
strings. A well-formed name or URI the consumer does not publish is
refused before anything runs: `-32602` for a tool, and for a resource
`-32002` in the legacy era and `-32602` in the modern one.

A caller building a message in PHP (a test, or an embedder bypassing
both transports) cannot write `{}` and `[]` differently in an array
literal. `Kinetis\McpProtocol\JsonObject` marks a value as an object:
`new JsonObject()` is accepted exactly like a decoded `{}`, and
`JsonRpcCodec::toObjectTree()` converts a tree holding markers back into
the `stdClass`/array shape a consumer receives, so a marker never reaches
consumer code.

## Error catalogue

| Code | Message | Raised when |
|---|---|---|
| `-32700` | `Parse error.` | The body or line is not valid JSON, or a stdio line exceeded the payload cap. |
| `-32600` | `Invalid Request.` | The envelope is malformed, including a top-level array. HTTP also uses it, with its own message, for a missing or unsupported legacy `MCP-Protocol-Version`. |
| `-32601` | `Method not found: "…".` | The method is not one this server answers in the request's era (see "Protocol revisions"). |
| `-32602` | varies | A named object has the wrong shape; `name`, `uri`, `protocolVersion`, `capabilities`, `clientInfo`, the modern `_meta` version or capabilities, or listen's `notifications` is missing or malformed; `progressToken` has the wrong type; a `cursor` was sent; the tool name is not registered; in the modern era, `resources/read` names a URI the consumer does not publish, with `error.data.uri`; `inputResponses` is not an object, `requestState` not a string, an answer does not match its question, or a `requestState` is refused (see "Elicitation"). |
| `-32002` | `Resource not found: "…".` | Legacy only: `resources/read` names a URI the consumer does not publish; `error.data.uri` carries it. |
| `-32020` | varies | HTTP, modern only: a required header is missing or malformed, or differs from the body. |
| `-32021` | `Missing required client capability.` | Modern only: the consumer needs a capability the request did not declare; `error.data.requiredCapabilities` names it. |
| `-32022` | `Unsupported protocol version.` | Modern only: `_meta` names a version other than `2026-07-28`; `error.data` carries `supported` and `requested`. |
| `-32603` | `Internal error.` | An unexpected exception outside a tool call, including a resource method or task runner that throws (`KinetisMcpApplication` logs either first), a response the consumer made unencodable, or a tool asking the user while `MCP_STATE_KEY` is unset. |

A tool that runs and fails is not in this table.
`KinetisMcpApplication::callTool()` catches it and returns a result with
`isError: true`:

- A `ValidationException` carries its violations as
  `{"errors": [...]}` in the text content, each entry with a segmented
  `path`, a stable `code`, a `message` and its `parameters`: the
  structure the HTTP renderer puts in its RFC 9457 document, never that
  document itself. Invalid UTF-8 in a violation is substituted rather
  than failing the encode. `KinetisMcpApplication::validationFeedback()`
  builds this text, and `kinetis/neuron` returns the same text to an
  agent calling a tool in process ({doc}`neuron`).
- Any other exception, including a tool result that cannot be
  JSON-encoded, becomes the fixed text `Tool execution failed.`.

A read has no error result of its own: a resource method that throws
becomes `-32603` with the fixed message `Internal error.`. Every
unexpected exception the protocol server catches is redacted the same
way, and its text is discarded rather than reported: a consumer that
wants diagnostics writes them before letting the exception reach that
boundary. A resource method's string return value is its `text`;
anything else is JSON-encoded.

Containment covers the response as well as the exceptions on the way to
it. A consumer chooses the bytes in a tool result, a resource's text, and
a protocol error's own message and data, and any of them can be a string
PHP accepts and JSON refuses. The protocol server checks every envelope
before returning it and answers the same generic `-32603` under the
request's own id when it cannot be encoded (never the bytes, and never a
repaired version of them), since altered content under a successful result
would be a worse answer than an honest failure. Encoding those bytes
where the frame is written would instead end a persistent stdio process
and lose every message queued behind the bad one.

The real exception, in every case, goes to the `Psr\Log\LoggerInterface`
passed to `KinetisMcpApplication`, `NullLogger` by default. The package's
bootstrap passes the container's logger, so `mcp:serve` and `/mcp` both
log through the application's binding (see {doc}`logging`). A logger that
throws is caught and discarded; it can never replace the response or stop
a stdio process.

## Progress streaming

A `Kinetis\Mcp\ProgressReporter`-typed tool parameter is injected by
type. It is excluded from the tool's `inputSchema`, never required of a
call, and an argument of that name sent by a client is
`unexpected_field`.
`report(int|float $progress, int|float|null $total = null, ?string $message = null)`
calls the protocol package's emitter inline, on the tool's own call
stack, and returns when the transport has taken the notification. Over
stdio that is once the line is written. Over HTTP the tool keeps
running in the Fiber that dispatched the request, and waits on the
event loop until the stream has written the event. Without
`_meta.progressToken` on the request, `report()` does nothing, so a tool
calls it unconditionally.

Each report becomes one notification. `total` and `message` are omitted
when not given, rather than written as `null`: an absent optional and an
explicit null are different values, and only the first means "not
reported":

```{code-block} json
{"jsonrpc": "2.0", "method": "notifications/progress", "params": {"progressToken": "reindex-1", "progress": 2, "total": 3, "message": "halfway"}}
```

Over stdio, each notification is one line written before the response
line.

Over HTTP, a `tools/call` request carrying a well-formed
`_meta.progressToken` is answered with an event stream
({ref}`server-sent-events`). Each notification is one `data: <json>`
event, written through the runtime's response writer before `report()`
returns, and the final event is the JSON-RPC response. A client that
leaves ends the stream at the write that finds it gone; the tool runs
to its end, its later notifications and its result are discarded, the
request scope is disposed after it returns, and the emitter then ends
with the `ClientGoneException` that write threw. That is the legacy
behaviour; a modern stream is cancelled instead (see "Cancellation"). The status is `200` because headers are sent before
the tool runs, so a JSON-RPC error arrives in that final event. Every
other request gets one buffered JSON response, including one whose
`progressToken` has the wrong type, which is rejected as `-32602` rather
than streamed.

A `tools/call` notification (`id` absent) never opens a stream and
never runs the tool. It gets `202` with no body.

### Cancellation

In the modern era, closing a call's event stream cancels the call. The
controller passes the protocol server a cancellation signal that turns
true once the stream has ended or the runtime reports the client gone
(`Kinetis\Runtime\ClientConnectionInterface::isGone()`; see
{doc}`runtime-adapters` for when each runtime observes it). From then on
`ProgressReporter::isCancelled()` is true and `report()` throws
`Kinetis\McpProtocol\Exception\RequestCancelledException` instead of
emitting. `KinetisMcpApplication` lets that exception through unlogged
rather than turning it into an error result, and the final response is
not written, since nothing may be sent for a cancelled request. A tool
that catches the exception and returns anyway still has its result
discarded.

Cancellation is cooperative: a tool that neither reports nor asks runs
to its end. Nothing else is cancelled while it runs: not a buffered JSON
call, not a legacy call, whose revision does not treat a disconnect as
cancellation, and not a stdio call, because the stdio loop reads the
next line only after the current call has been answered.

## Elicitation

A tool asks the user through a `Kinetis\Mcp\Elicitation`-typed
parameter, injected by type like `ProgressReporter` and likewise
excluded from `inputSchema`; an argument of that name is
`unexpected_field`. Revision `2026-07-28` carries the question as a
multi round-trip request: the call is answered with an input-required
result, and the client retries the same `tools/call` with the answers.
Only `tools/call` asks; a resource read never does.

### The rounds

The first time a run reaches `elicit($key, $message, $schema)` for a key
it has no answer to, the call stops and is answered:

```{code-block} json
{"jsonrpc": "2.0", "id": 1, "result": {"resultType": "input_required", "inputRequests": {"approve": {"method": "elicitation/create", "params": {"mode": "form", "message": "Refund 40 EUR for order 7?", "requestedSchema": {"type": "object", "properties": {"reason": {"type": "string", "maxLength": 200}}}}}}, "requestState": "eyJ2Ijox….Qm9n…", "_meta": {"io.modelcontextprotocol/serverInfo": {"name": "Kinetis", "version": "1.13.0"}}}}
```

The client retries with the same `name` and `arguments`, a new id, the
answers keyed as asked, and `requestState` unchanged:

```{code-block} json
{"jsonrpc": "2.0", "id": 2, "method": "tools/call", "params": {"name": "refund_order", "arguments": {"orderId": 7}, "inputResponses": {"approve": {"action": "accept", "content": {"reason": "damaged"}}}, "requestState": "eyJ2Ijox….Qm9n…", "_meta": {"io.modelcontextprotocol/protocolVersion": "2026-07-28", "io.modelcontextprotocol/clientCapabilities": {"elicitation": {"form": {}}}}}}
```

The tool runs again from the start. A run stops at the first
`elicit()` it has no answer to, so a tool asking two things in turn
takes three runs, and the second state carries the first answer
forward. `elicitAll([$key => new ElicitationRequest($message, $schema), …])`
asks several in one round: `inputRequests` carries every key it has no
answer to, and it returns the answers keyed the same way. A retry
answering some of them is asked again for the rest only, under a state
carrying the answers it gave, within the same round and size limits. A
retry that leaves a pending key unanswered is asked again for it under a
new state. A member of `inputResponses` the state did not ask
for is ignored, and so are the `inputResponses` of a call carrying no
`requestState`: answers reach a tool only under a verified state.

Over HTTP the input-required result is an ordinary `200`, streamed in
the final event when the call carried a progress token.

### What may be asked

`requestedSchema` is the revision's restricted subset, checked when the
tool calls `elicit()`: `type: "object"`, `properties`, an optional
`required` naming them and an optional `$schema`, and nothing else. Each
property is one of:

| Kind | Schema |
|---|---|
| String | `type: "string"`, optional `minLength`, `maxLength`, `format` (`email`, `uri`, `date`, `date-time`), `default` |
| Number | `type: "number"` or `"integer"`, optional `minimum`, `maximum`, `default` |
| Boolean | `type: "boolean"`, optional `default` |
| Single-select enum | `type: "string"` with `enum` (optionally `enumNames`), or `oneOf` of `const`/`title` pairs |
| Multi-select enum | `type: "array"`, `items` of `type: "string"` with `enum`, or of `anyOf` `const`/`title` pairs, optional `minItems`, `maxItems`, `default` |

Every property may carry `title` and `description`. A nested object, an
array of anything else, or any other keyword throws
`InvalidArgumentException`, which fails the tool like any exception:
`Tool execution failed.`, logged.

### What is accepted

An answer is `{"action": "accept" | "decline" | "cancel", "content": {…}}`.
A declined or cancelled answer reaches the tool with no content. An
accepted one must answer only the schema's properties, include every
required one, and give each a value of its kind: a string within its
length bounds (counted in characters) and among its enum values, a
number within its range (an integer for `integer`; `5.0` counts as
`5`), a boolean, or a list of the enum's strings within its item
bounds. `format` is a hint for the client's form and is not checked.
Any other answer is `-32602` naming its key, and the property when one is at fault.

### The request state

`requestState` is `<payload>.<signature>`, both base64url without
padding. The payload is JSON:

| Member | Meaning |
|---|---|
| `v` | The format version, `1` |
| `tool` | The tool name |
| `args` | SHA-256 of the call's `arguments`, with object members sorted at every depth |
| `sub` | The caller: `user:` and the JSON-encoded id of the request scope's registered `CurrentUserInterface`, or `anonymous` (every stdio call) |
| `exp` | Unix time the state expires: ten minutes after it was issued |
| `nonce` | 16 random bytes |
| `round` | How many times this call has asked, from `1` |
| `answers` | The checked answers used so far, as `action` and `content` only |
| `pending` | The keys the retry is to answer |

The signature is HMAC-SHA256 under `MCP_STATE_KEY` (at least 32 bytes)
over a fixed context string and the encoded payload, compared with
`hash_equals()`. The state is signed, not encrypted: the client can read
it, and it holds only the client's own answers and digests. A retry
presenting a state is verified before the tool runs:

| Refusal | Code | Message |
|---|---|---|
| Over 16384 bytes | `-32602` | `The "requestState" member exceeds 16384 bytes.` |
| A bad signature or a payload of another shape | `-32602` | `The "requestState" member failed verification.` |
| Past `exp` | `-32602` | `The "requestState" member has expired.` |
| Another `sub` | `-32602` | `The "requestState" member was issued to another caller.` |
| Another `tool` or `args` | `-32602` | `The "requestState" member was issued for another call.` |
| A `round` outside 1 to 8 | `-32602` | `The "requestState" member carries more rounds than a call may take.` |

Issuing is bounded too: a call asking a ninth time is `-32602` (`The
call asked for input more than 8 times.`), and so is a state that would
exceed 16384 bytes. Without a key no state is issued or accepted: the
call is `-32603 Internal error.` and the missing key is logged.

A state is not single-use. Within its ten minutes the client can present
it again, with the same answers, and the tool runs again. A tool whose
action must happen at most once records that it has, keyed on its
arguments.

### Who can be asked

A `2026-07-28` request is asked only when its `clientCapabilities`
declare form elicitation: `{"elicitation": {}}` or
`{"elicitation": {"form": {}}}`. Otherwise the call is `-32021` with
`data.requiredCapabilities` `{"elicitation": {"form": {}}}`, an HTTP
`400`, and no state is issued. A `2025-06-18` request cannot be asked:
that revision sends the question as a server-to-client request over a
session, and this server keeps none. Its `inputResponses` and
`requestState` are not read, and a tool that asks ends with
`isError: true` and the text `This tool needs input from the user, which
this server can ask for only from a client speaking MCP 2026-07-28.`

A tool called in process through `McpDispatcher` has nobody to ask:
`elicit()` and `elicitAll()` throw
`Kinetis\Mcp\Exception\ElicitationInterrupt` to the caller.
`kinetis/neuron`'s agent tools catch it and give the model an error
result saying the tool needs input from the user that cannot be asked
for there (see {doc}`neuron`).

A tool's telemetry span ends without a failure when the call stops to
ask, inline or as a task parking for its answer, and when it was
cancelled, by the client or through `tasks/cancel`.

## Tasks

The `io.modelcontextprotocol/tasks` extension is served when an
`Kinetis\Mcp\McpTaskRunner` is bound, which `kinetis/mcp-tasks` does
(see {doc}`mcp-tasks`). `server/discover` then advertises it:

```{code-block} json
{"capabilities": {"extensions": {"io.modelcontextprotocol/tasks": {}}, "tools": {}}}
```

Without a runner the extension is not advertised, every
`TaskSupport::Optional` tool runs inline, every `TaskSupport::Required`
one is refused as below, and `tasks/*` are unknown methods. The protocol side is `Kinetis\McpProtocol\McpTasks`, which an
`McpApplication` implements to serve them; `Task` and `TaskStatus` are
its wire types.

### Creating a task

A `tools/call` for a tool declared `task: TaskSupport::Optional` or
`TaskSupport::Required`, from a modern request whose
`clientCapabilities.extensions` carries
`io.modelcontextprotocol/tasks`, binds its arguments first. Argument
feedback is answered as an ordinary `isError: true` result, and no task
is created. Otherwise the call answers a `CreateTaskResult` once the
task is committed:

```{code-block} json
{"resultType": "task", "taskId": "6f1d9e0c4b2a…", "status": "working", "createdAt": "2026-12-28T10:00:00Z", "lastUpdatedAt": "2026-12-28T10:00:00Z", "ttlMs": 86400000}
```

Any other call to an optional tool runs it inline. Any other call to a
required one (a request without the extension, a `2025-06-18` request,
or no runner bound) is `-32021` with `data.requiredCapabilities`
`{"extensions": {"io.modelcontextprotocol/tasks": {}}}`, an HTTP `400`
for a modern request, and the tool does not run. `tools/list` describes
every tool the same way, whatever its task mode: the extension defines
no tool-level field for it. A task handle is never
sent to a request that did not declare the extension: an application
returning one anyway is answered `-32021`.

### Methods

Each takes `params.taskId`, a non-empty string, and requires the
extension on its own request: without it the request is `-32021` with
`data.requiredCapabilities` `{"extensions": {"io.modelcontextprotocol/tasks": {}}}`.
Over HTTP, `Mcp-Name` must equal `taskId`.

| Method | Params | Result |
|---|---|---|
| `tasks/get` | `taskId` | The task, `resultType: "complete"`, with its status's detail |
| `tasks/update` | `taskId`, `inputResponses` (an object) | `{"resultType": "complete"}` |
| `tasks/cancel` | `taskId` | `{"resultType": "complete"}` |

`tasks/get`'s detail is `inputRequests` for `input_required` (the
outstanding elicitations, in the shape of "Elicitation"), `result` for
`completed` (the tool result, `isError` included), and `error` for
`failed`:

```{code-block} json
{"resultType": "complete", "taskId": "6f1d9e0c4b2a…", "status": "failed", "statusMessage": "Tool execution failed.", "createdAt": "2026-12-28T10:00:00Z", "lastUpdatedAt": "2026-12-28T10:00:04Z", "ttlMs": 86404000, "error": {"code": -32603, "message": "Internal error."}}
```

An `input_required` task is shown only to a request that declares form
elicitation; any other is `-32021` naming it. `tasks/update` checks
every answer to an outstanding key against its request before it
delivers any: one that does not match is `-32602` and none of the
update's answers is delivered. An answer for a key that is not
outstanding is ignored. An `elicitAll()` in a task lists all its
requests in `inputRequests` at once; an update answering some of them
leaves the rest outstanding, and the task stays `input_required` until
every one is answered. `tasks/cancel` acknowledges, requests
cancellation and drops the task's outstanding questions, so the task
reads as `working` until the cancellation settles and a later answer is
ignored; the task may still complete.

The tool observes the cancellation at its next `elicit()` or
`ProgressReporter::report()`, and the task settles as `cancelled`. A
task's progress reports carry no `notifications/progress`: each one
reads the run's cancel flag (`WorkflowContext::stopIfCancelled()`), one
query that records nothing. A tool that does neither runs to its end.

A task id that does not exist, has expired, or belongs to another caller
is `-32602` with `Failed to retrieve task: Task not found` from all three
methods.

### Status

| Run | Status |
|---|---|
| Running, no question outstanding | `working` |
| Running, cancellation requested (a question it was waiting on included: `tasks/cancel` drops it) | `working` |
| Running, a question outstanding and no cancellation requested | `input_required` |
| Completed with the tool's result | `completed` |
| Completed after the tool threw | `failed`, `-32603` |
| Completed after the tool asked a client that did not declare form elicitation | `failed`, `-32021` with `data.requiredCapabilities` `{"elicitation": {"form": {}}}` |
| Failed, cancelled | `cancelled` |
| Failed otherwise (the caller could not be restored, the tool is not registered) | `failed`, `-32603` |

### The task table

`kinetis_mcp_tasks`, on the workflow tables' connection:

| Column | Holds |
|---|---|
| `task_id` | 32 lowercase hex digits from 16 random bytes; the run is `mcp-task:<task_id>` |
| `principal_hash` | SHA-256 of the caller's class, a NUL byte and its JSON-encoded id, or of `anonymous` |
| `principal_class`, `principal_id` | The caller's class and JSON-encoded id, null for an anonymous caller |
| `tool`, `arguments` | The tool name and its arguments as JSON |
| `elicitation` | Whether the starting request declared form elicitation |
| `input_requests` | The outstanding requests, a JSON object keyed as `inputRequests` |
| `created_at`, `last_updated_at` | Unix seconds |

A task expires `MCP_TASK_TTL_SECONDS` after `last_updated_at`; the
reported `ttlMs` is that moment counted from `created_at`.

## The `mcp` middleware group

`McpController` references the `mcp` group with `#[Middleware('@mcp')]`,
and the group resolves from each request's scope like any route
middleware (see {doc}`middleware`). Members run by descending
`#[AsMiddlewareGroup]` priority:

| Priority | Member |
|---|---|
| `100` | `Kinetis\Mcp\Http\McpOriginMiddleware`, always present |
| `50` (the attribute's default) | the application's own members, such as an authentication middleware |
| `0` | `Kinetis\Mcp\Http\McpIdentityGuardMiddleware`, always present |

`McpOriginMiddleware` reads `MCP_ALLOWED_ORIGINS` as a comma-separated
list of exact values, each trimmed. A request without an `Origin` header
passes; one whose `Origin` is not listed is `403`. The Streamable HTTP
specification requires this check against DNS rebinding. Its permanent
membership is also what guarantees the group exists whenever the
package is installed.

`McpIdentityGuardMiddleware` passes a request when `MCP_HTTP_PUBLIC` is
true or when `CurrentUserInterface` is registered on the request's scope
(`RequestScope::isRegistered()`, which an autowired instance does not
satisfy). Otherwise it answers `401` before `McpController` is
constructed: nothing is dispatched, and the body is the framework's own
`{"error": "Unauthenticated."}`. It sends no `WWW-Authenticate`
challenge, since the scheme belongs to the authentication middleware,
and nothing in the response distinguishes a missing identity from a
closed endpoint. A middleware registering only a concrete user class
does not open the endpoint.

`MCP_HTTP_PUBLIC` is a typed `Kinetis\Config` boolean read from the
boot-time environment (see {doc}`config`): a value that is not a
recognized boolean throws `InvalidConfigValueException`, and the
endpoint stays closed.

The stdio transport has no group, no guard and no `MCP_HTTP_PUBLIC`.

Global middleware wraps `/mcp` like every route, including
`RequestBodyMiddleware` (see {doc}`middleware`), which bounds and stages
the body before routing: an oversized body, with or without an honest
`Content-Length`, is `413` before `McpServer` sees it.

### Compiled group membership

A middleware group's membership is compiled into
`.kinetis-cache/compiled.php` (see {doc}`caching`), and a published
artifact is superseded only by a rebuild or a cache format change. A
deployment that pre-warms the cache runs `kinetis build` in every deploy
that changes the group's members (adding an authentication middleware,
or upgrading `kinetis/mcp`), or it keeps serving `/mcp` with the
membership it was built with. Development's live discovery, and a
production deployment that compiles lazily against an empty
`.kinetis-cache/`, pick up the change with nothing extra to do. An
artifact built by a `kinetis/mcp` older than 1.13, whose tools carry no
task mode, is rejected with
`Kinetis\Cache\Exception\InvalidCacheArtifactException`, and the boot
that rejects it compiles live and publishes a new one, so the upgrade
deploy runs `kinetis build` to spare its workers that compile.

## Request scope and disposal

**Over HTTP**, `/mcp` is an ordinary route and gets the full request
lifecycle: a fresh `RequestScope` per request, every
`AppScope::onRequestScopeCreated()` initializer run on it, and
`kinetis/database-bridge`'s lazy `TransactionGuard` (see
{doc}`container`), the tool or resource class and its dependencies
resolved from it, and disposal once the response is written. A tool
constructor-injecting `RequestScope` receives that live scope, and
whatever an `mcp`-group middleware registered on it.

A progress-streamed call runs on the same scope. `Kernel` keeps a
streaming response's scope alive until the stream is settled and then
disposes it (see {doc}`container`), so everything the middleware
published (`CurrentUserInterface`, a concrete class alongside it such
as `JwtUser`, anything else request-scoped) is still there when the
tool runs. A disposal failure there is contained and logged rather than
raised.

**Over stdio**, `mcp:serve` wraps the shared server in
`Kinetis\Mcp\ScopedMessageHandler`, which is where every lifecycle rule
lives: each decoded message gets a scope from
`AppScope::createRequestScope()` with every initializer run, and the
scope is disposed (followed by `gc_collect_cycles()`) in a `finally`
once the response has been computed and before the loop writes its frame.
Disposal never throws: a failure is logged through `AppScope`'s logger,
since the message's own scope is already disposed, and the loop moves on
to the next line. Progress notifications may already have been written by
then; they belong to the tool that was still running. A parse error the
codec answers on its own never reaches the handler, so it creates no
scope.

On both transports, a disposal failure never suppresses a response that
was written and never produces a second JSON-RPC message. A write
failure (a closed or broken stdout, or, on the streamed HTTP transport,
an output-buffer handler throwing during the flush) propagates as the
primary failure, with the scope still disposed underneath it. The data
being written was already encoded once inside the server, so a tool's
result cannot cause it. Nothing about disposal timing changes when
progress notifications are written.

State a tool registers on its scope does not survive to the next
message. Only a hand-rolled transport that drives the protocol server
without `ScopedMessageHandler` shares the dispatcher's own container
across messages.

### Stdio framing

`Kinetis\McpProtocol\StdioLoop` is the transport: one JSON-RPC message
per line on stdin, one frame per response on stdout, synchronous and one
message at a time, which is the backpressure. Each line is answered in
its own era, and a call cannot be cancelled while it runs. EOF ends the loop and
returns normally: a client closing the pipe is how a stdio server is
stopped.

Input is read in bounded chunks, never a whole-line `fgets()`, and a
message payload is capped at 2 MiB, matching the framework's default
`MAX_BODY_SIZE`. A line past the cap is drained through its next
terminator or to EOF, answered with exactly one `-32700` under `id: null`,
and the next frame is then processed normally. A full chunk arriving with
no terminator is not oversized on that ground alone: only the accumulated
payload decides, and a final line at EOF with no terminator is a complete
message.

Only `\r` and `\n` are stripped before decoding, never a bare `trim()`,
which would also remove NUL and vertical-tab bytes and turn invalid input
into accepted input. A line holding only spaces or tabs is skipped as a
blank.

Every frame (a progress notification or a response) is written whole:
the loop repeats `fwrite()` until the encoded message and its newline are
written, because `fwrite()` may accept fewer bytes than given when the
reader of a pipe falls behind. A write that stops making progress (a
`false` or a `0`) throws
`Kinetis\McpProtocol\Exception\StdioWriteException` with the bytes
written and the total, and ends the loop, since nothing can safely follow
a partial frame.

A failed progress write is never allowed to reach the tool, where it
would be caught as an ordinary tool failure and that failure then written
into the corrupted stream. The loop records it, skips every later
notification for that message, and re-throws it once the handler returns,
before any final response is attempted.

There is no output cap. A tool result has no universal safe size, so each
consumer bounds its own.

## Argument binding

A tool call's arguments are one decoded JSON object, read under
`Kinetis\Validation\InputSource::Json`: the vocabulary of a JSON HTTP
body, and the one the tool's `inputSchema` promises. A parameter typed
`int` takes the JSON number `42`, not the string `"42"`; see
{doc}`routing-validation`'s "Scalar type checking".

- An argument the method requires and the call omitted is `required` at
  that argument's path.
- An explicit `null` for a parameter whose type refuses it is
  `null_not_allowed`, for a DTO-typed parameter as much as a scalar.
- An `#[ObjectMap] array` parameter, published as
  `{type: object, additionalProperties: true}`, takes a JSON object of
  any keys and receives it as a plain PHP array, nested objects
  included. With `#[ObjectMap(keepObjects: true)]` the parameter is
  still an array of the object's members, but every nested JSON object
  is a `stdClass` and every JSON array a list, so `{}` and `[]` stay
  distinct. A JSON array is `not_a_json_object` and a scalar
  `type_mismatch`, at that argument's path. `#[ObjectMap]` on a
  parameter not typed `array`, or beside `#[ListOf]`, is refused at
  registration and when the binding plan is derived.
- The arguments object is closed, as the schema's
  `additionalProperties: false` says: a key naming no parameter is
  `unexpected_field` on its own path. A DTO-typed argument's object is
  closed one level in, and so is every DTO nested inside it.
- Every failure a call has (unknown, missing, wrong-typed, or refused
  by a rule) arrives together in one result.

A tool parameter declares a single named type. A union or intersection
has no truthful `inputSchema`, so it is refused when the tool is
registered, including the `T|Absent` presence union, which belongs to a
DTO constructor field (see {doc}`routing-validation`'s "Required,
optional, and absent fields"); a DTO-typed argument may use it on its
own fields. Deriving the binding plan refuses the same declaration in
the same words, so what a method may declare does not depend on the path
that reached it.

The `inputSchema` is built from the method's parameters and their
constraint attributes, as for an HTTP request body. `#[Regex]` and
`#[NotBlank]` have no JSON Schema keyword, so they check an argument at
runtime only; see {doc}`routing-validation`'s "Validation constraints".

Registration reads public methods. A tool name and a resource URI are
each unique across every registered class: two methods claiming one
(in the same class or in two packages) throw
`Kinetis\Mcp\Exception\DuplicateDefinitionException` naming both
`Class::method()` pairs, so the schema from `tools/list` is always the
one `tools/call` invokes. Registering the same class twice is a no-op.
Discovery scans the application's production `autoload.psr-4` roots and
every installed package's `extra.kinetis` scan roots;
`MCP_DISCOVERY_PATHS` restricts the application scan (see {doc}`cli`'s
"Restricting discovery"), and a production build compiles the registry
into the cache (see {doc}`caching`).

## See also

- {doc}`mcp`: the task-first guide.
- {doc}`appendix-packages`: `kinetis/mcp-protocol` and its three
  consumers in the package map.
- {doc}`appendix-configuration`: every `MCP_*` key.
- {doc}`middleware`: middleware groups and `CorsMiddleware`.
- {doc}`container`: request scopes and disposal.
