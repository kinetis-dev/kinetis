# Model Context Protocol (MCP)

````{note}
Not part of core. Install it separately:

```{code-block} sh
composer require kinetis/mcp
```
````

`kinetis/mcp` lets an AI agent discover and call your application's
code over the [Model Context Protocol](https://modelcontextprotocol.io).
Mark a method with `#[McpTool]` or `#[McpResource]`, and the
`kinetis mcp:serve` stdio command and the `POST /mcp` HTTP route serve
it; installing the package registers both. The server implements the
`2026-07-28` protocol revision and, for clients that still open with an
`initialize` handshake, `2025-06-18`, over the JSON-RPC and stdio
mechanics in `kinetis/mcp-protocol` (see [Protocol
revisions](#protocol-revisions)). {doc}`appendix-mcp` holds the wire contract
behind this page. To give an agent Kinetis's own documentation instead,
see {doc}`mcp-docs`, a separate package served on its own or through
{doc}`orbitron`.

## Expose a tool and a resource

```{code-block} php
use Kinetis\Mcp\Attributes\McpResource;
use Kinetis\Mcp\Attributes\McpTool;
use Kinetis\Validation\Constraints\GreaterThan;
use Kinetis\Validation\Constraints\In;

final readonly class ShippingTools
{
    private const array EUR_PER_KG = ['DE' => 4.5, 'FR' => 5.0, 'US' => 12.0];

    #[McpTool(name: 'quote_shipping', description: 'Quote the shipping price of a parcel')]
    public function quote(
        #[In(['DE', 'FR', 'US'])] string $country,
        #[GreaterThan(0)] int $grams,
    ): array {
        return [
            'country' => $country,
            'priceEur' => round(self::EUR_PER_KG[$country] * $grams / 1000, 2),
        ];
    }

    #[McpResource(
        uri: 'shipping://rates',
        name: 'shipping-rates',
        description: 'Shipping price per kilogram by destination country',
        mimeType: 'application/json',
    )]
    public function rates(): array
    {
        return self::EUR_PER_KG;
    }
}
```

Put the class under any production `autoload.psr-4` root in your
`composer.json`. Discovery finds every public method carrying either
attribute, with no directory convention and nothing to register. The
class resolves from the request's container like a controller, so it
constructor-injects the services it needs. A tool's return value
reaches the agent JSON-encoded as text, except a `ToolResult`, which
reaches it as built (see [Error handling](#error-handling)). A resource
that returns a string is served as-is, and anything else is
JSON-encoded, under its `mimeType` (`text/plain` by default).
Tool names and resource URIs are unique across the application and its
packages; a duplicate fails registration with
`DuplicateDefinitionException`. {doc}`cli`'s "Restricting discovery"
bounds the scan, and production reads tools and resources from the cache
`kinetis build` compiles (see {doc}`caching`).

A call's arguments are one JSON object with a member per parameter. The
tool's published `inputSchema` is generated from the parameters and
their constraint attributes (the ones an HTTP request body uses; see
{doc}`routing-validation`), so the agent sees `country` as one of three
strings and `grams` as an integer above zero. Values keep their JSON
types: `grams` accepts `2500`, not `"2500"`. A class-typed parameter
receives a JSON object hydrated and validated as that DTO; an
`#[ObjectMap] array` parameter accepts a JSON object of any keys as a
plain PHP array, and `#[ObjectMap(keepObjects: true)]` keeps every
nested JSON object a `stdClass` so `{}` survives. A missing argument, an unknown key and a broken rule
come back together in one tool result with `isError: true`, which the
agent can correct its call from (see [Error handling](#error-handling)).
A parameter declares one named type; a union is refused at
registration. {doc}`appendix-mcp`'s "Argument binding" has the complete
rules.

## Run over stdio

```{code-block} sh
php vendor/bin/kinetis mcp:serve
```

A local MCP client registers this command and launches it as a
subprocess: one JSON-RPC message per line on stdin, one response per
line on stdout, until stdin closes. Each line is answered in the
revision it speaks, so the process serves a `2026-07-28` client and a
`2025-06-18` client alike; see [Protocol revisions](#protocol-revisions).

stdio has no origin check, no authentication and no `MCP_HTTP_PUBLIC`.
The process runs with the application's configuration and belongs to
whoever launched it, so give the command only to a client you trust with
the application.

HTTP middleware does not run on this transport. A tool that requires an
authenticated caller must therefore constructor-inject
`CurrentUserInterface`, even if it also injects a concrete user for
provider-specific claims. Without authentication the interface cannot be
resolved and the tool fails closed; a concrete autowirable user by itself
can instead become a new, disconnected object.

## Protocol revisions

The server chooses a revision for every message on its own and
remembers nothing between messages:

- A request whose `params._meta` declares
  `io.modelcontextprotocol/protocolVersion` is served as `2026-07-28`, the
  stateless revision. It also declares the client's capabilities, which
  hold for that one request. `server/discover` answers the supported
  versions (`["2026-07-28"]`), the capabilities and the server's
  identity; a request naming any other version is refused with `-32022`
  and that list. `ping` and `logging/setLevel` do not exist in this
  revision.
- `initialize`, and every message after it that carries no such `_meta`,
  is served as `2025-06-18`. `initialize` always answers with
  `2025-06-18`, whichever revision the client asked for, and the client
  decides whether to continue.

Every `2026-07-28` result carries `resultType: "complete"`. Discovery,
`tools/list`, `resources/list` and `resources/read` carry the caching
hints `ttlMs: 0` (re-fetch whenever needed) and `cacheScope`: `public`
for discovery and the lists, which are the same for every caller, and
`private` for a read, whose content may depend on who reads it.
`subscriptions/listen` is answered but grants no notification type,
because the tool and resource lists never change while the application
runs: the server acknowledges an empty filter and ends the subscription
at once. {doc}`appendix-mcp`'s "Protocol revisions" has the wire shapes.

## Serve over HTTP

`POST /mcp` is an ordinary route of your application, served by the
same runtime as the rest of it (see {doc}`runtime-adapters`). It answers
`401` to every request until you decide how callers are identified.
`GET` and `DELETE` answer `405`.

### Securing the HTTP transport

**Establish the caller's identity.** `/mcp` runs the `mcp` middleware
group, whose last member lets a request through only when a middleware
ahead of it has registered `Kinetis\Http\CurrentUserInterface` on the
request's scope. The authentication middleware in `kinetis/auth` and
`kinetis/auth-jwt` both do, so joining the group with an empty subclass
is the whole integration:

```{code-block} sh
composer require kinetis/auth
```

```{code-block} php
use Kinetis\Auth\BearerAuthMiddleware;
use Kinetis\Http\Attributes\AsMiddlewareGroup;

#[AsMiddlewareGroup('mcp')]
final readonly class McpAuthMiddleware extends BearerAuthMiddleware {}
```

`BearerAuthMiddleware` accepts no token on its own. It hands the
`Authorization: Bearer` credential to the `UserProviderInterface` your
application binds, and issuing and storing tokens is the application's
job (see {doc}`auth`). Extend `JwtAuthMiddleware` instead to verify
signed JWTs (see {doc}`auth-jwt`), or join the group with a middleware of
your own that registers `CurrentUserInterface`; registering only a
concrete user class leaves the endpoint closed. A tool
constructor-injects `CurrentUserInterface` and receives the caller of
that message. If the tool also needs claims from `auth-jwt`, inject
`JwtUser` alongside the interface rather than replacing it; the interface
keeps the same tool closed when it is reached over stdio, where this
middleware group does not run.

With that middleware in place, a request carries a token your
`UserProviderInterface` resolves, plus the protocol headers:

```{code-block} bash
curl -X POST http://localhost:8080/mcp \
    -H "Authorization: Bearer $MCP_TOKEN" \
    -H "Content-Type: application/json" \
    -H "MCP-Protocol-Version: 2026-07-28" \
    -H "Mcp-Method: tools/list" \
    -d '{"jsonrpc": "2.0", "id": 1, "method": "tools/list", "params": {"_meta": {"io.modelcontextprotocol/protocolVersion": "2026-07-28", "io.modelcontextprotocol/clientCapabilities": {}}}}'
```

An MCP client sets the protocol headers itself. A `2026-07-28` request
mirrors its version and method, and for `tools/call` and
`resources/read` its tool name or resource URI (`Mcp-Name`), in headers
that must match the body: a missing or differing one is `400`. A
`2025-06-18` client sends `MCP-Protocol-Version: 2025-06-18` on every
message after `initialize`. {doc}`appendix-mcp`'s "Streamable HTTP" has
both rule sets and their status codes. Configure the token as the
client's `Authorization` header. Both authentication middleware read the
credential from that header only, so a token never belongs in the
endpoint URL, where proxies and access logs record it.

**Allow anonymous callers.** An endpoint meant for anonymous
callers, with no authentication middleware in the group, says so:

```{code-block} text
:caption: .env
MCP_HTTP_PUBLIC=true
```

Every tool and resource is then callable by anyone who can reach
`/mcp`. A value that is not a boolean is a configuration error and
leaves the endpoint closed.

**Browser clients: list the origin.** A request carrying an `Origin`
header is refused with `403` unless that exact origin is listed:

```{code-block} text
:caption: .env
MCP_ALLOWED_ORIGINS=https://agent.example.com
```

The list is comma-separated and empty by default. Requests without an
`Origin` header (command-line clients and server-to-server calls) are
unaffected. This check guards against DNS rebinding and is not CORS: a
page served from another origin also needs the application's global
`CorsMiddleware` to admit that origin and allow the `Authorization`,
`MCP-Protocol-Version`, `Mcp-Method` and `Mcp-Name` request headers (see
{doc}`middleware`).

The origin check runs first, your middleware next, and the identity
check last; {doc}`appendix-mcp`'s "The `mcp` middleware group" gives the
priorities and exact responses. A deployment that pre-warms
`.kinetis-cache/` runs `kinetis build` whenever the group's members
change, including a `kinetis/mcp` upgrade (see "Compiled group
membership" there). An artifact an older `kinetis/mcp` built is
rejected with `InvalidCacheArtifactException`; the boot that rejects it
compiles live and publishes a new one, which `kinetis build` in the
upgrade deploy does ahead of time.

## Each message is its own request

Both transports handle every message on a fresh request scope. The tool
class and its dependencies resolve from it, every request-scope
initializer runs on it, and `kinetis/database-bridge`'s lazy
`TransactionGuard` (see {doc}`container`) covers a tool as it covers a
controller; the scope is disposed once the response is written. The caller's identity and
anything else a middleware or tool registers on the scope never reach
the next message, over stdio as over HTTP. A disposal failure is logged
and never replaces a response already written; see
{doc}`appendix-mcp`'s "Request scope and disposal".

## Progress

```{code-block} php
use Kinetis\Mcp\Attributes\McpTool;
use Kinetis\Mcp\ProgressReporter;

// A method on a tool class whose constructor injects $orders and $index.
#[McpTool(name: 'reindex_orders', description: 'Rebuild the search index for every order')]
public function reindexOrders(ProgressReporter $progress): array
{
    $ids = $this->orders->allIds();
    $done = 0;

    foreach ($ids as $id) {
        $this->index->reindex($id);
        $progress->report(++$done, total: count($ids));
    }

    return ['reindexed' => $done];
}
```

The server injects `ProgressReporter`; it is not an argument and does
not appear in `inputSchema`. A client asks for progress by sending
`_meta.progressToken` with its `tools/call`. Over stdio, each `report()`
writes a `notifications/progress` line before the result. Over HTTP, that
request is answered as an event stream ({ref}`server-sent-events`):
progress events as they are reported, then the result as the final
event. A stream has already sent
status `200`, so an error arrives inside that final event. Without a
token, `report()` does nothing, so a tool calls it unconditionally.
{doc}`appendix-mcp`'s "Progress streaming" has the wire shapes.

### Cancellation

A `2026-07-28` client cancels a streamed call by closing its stream.
Cancellation is cooperative: once the runtime has seen the client leave,
`$progress->isCancelled()` is true and the next `report()` throws
`Kinetis\McpProtocol\Exception\RequestCancelledException`. Let it
propagate: the call ends, nothing more is written for it, and it is not
logged as a failure. A tool that reports nothing for a long time checks
`isCancelled()` itself.

The departure is seen only where the runtime observes it (see
{doc}`runtime-adapters`): the Kinetis HTTP server as soon as the
connection closes, AMPHP and FrankenPHP worker mode at the next write
to it: a progress event, or the stream's heartbeat, which is written
while the tool waits on the event loop. A call answered as
one buffered JSON response, a `2025-06-18` call, and a call over stdio
cannot be cancelled while it runs: stdio handles one message at a time,
so a `notifications/cancelled` is read only after the call it names has
been answered.

## Ask the user

A tool that must not act without a person's go-ahead, or that needs a
value only they can give, asks for it with `Elicitation`, which the
server injects by type like `ProgressReporter`:

```{code-block} php
use Kinetis\Mcp\Attributes\McpTool;
use Kinetis\Mcp\Elicitation;

// A method on a tool class whose constructor injects $orders.
#[McpTool(name: 'refund_order', description: 'Refund an order once the user approves')]
public function refund(int $orderId, Elicitation $elicitation): array
{
    $order = $this->orders->find($orderId);

    $answer = $elicitation->elicit('approve', "Refund {$order->total} EUR for order {$orderId}?", [
        'type' => 'object',
        'properties' => ['reason' => ['type' => 'string', 'maxLength' => 200]],
    ]);

    if (!$answer->accepted()) {
        return ['refunded' => false, 'action' => $answer->action->value];
    }

    $this->orders->refund($orderId, $answer->content['reason'] ?? null);

    return ['refunded' => true];
}
```

`elicit()` takes a key naming the question, the message the user sees,
and the form as a flat JSON Schema object: strings, numbers, integers,
booleans and enums, with `'properties' => []` asking for approval
alone. The answer is an `ElicitationResponse`: its `action` is
`Accept`, `Decline` or `Cancel`, and an accepted answer's `content` holds
the submitted values, already checked against the schema.

The call does not wait for the answer. Revision `2026-07-28` asks
through the client: the first time the tool reaches `elicit()` for a
key, the call stops and the client receives the question. Once the user
answers, the client calls the tool again with the same arguments and
the answer, and the tool runs from the start; this time `elicit()`
returns the answer. A tool asking two things stops twice, and the first
answer comes back on the third run as well. To ask several at once, pass
`elicitAll()` the questions keyed as `elicit()` keys one, each an
`ElicitationRequest($message, $schema)`: the call stops once for all of
them, and it returns the answers under the same keys. So:

- Everything before the last `elicit()` or `elicitAll()` runs on every
  round. Read first, ask, and only then change anything.
- Make the action idempotent on the tool's arguments. An answer is not
  single-use: the client can repeat the final call within the answer's
  ten-minute lifetime and run the action again. A tool that must act at
  most once records that it has, keyed on its arguments.
- Let the exception `elicit()` throws while it waits propagate. It is
  how the call stops, and it is not logged as a failure.

The answers travel through the client in a `requestState` the server
signs with `MCP_STATE_KEY` (see {doc}`appendix-configuration`), which
must be set before any tool asks: without it, the call fails with
`Internal error.`. The state is bound to the tool, its arguments and the
caller, so it cannot be replayed for another call or by another user.

Only a client that declares form elicitation can be asked; any other
`2026-07-28` client gets `-32021`, an HTTP `400`. A `2025-06-18` client
cannot be asked at all, because that revision asks through a session
this server does not keep: the call ends as an error result saying the
tool needs a `2026-07-28` client. {doc}`appendix-mcp`'s "Elicitation"
has the wire shapes, the schema subset and every refusal.

## Run a tool as a task

A tool that takes longer than a client waits on one request, or that
waits for a person, can run as a task of the MCP tasks extension:
declare it `#[McpTool(name: …, description: …, task: TaskSupport::Optional)]`
(`Kinetis\Mcp\TaskSupport`) and install {doc}`mcp-tasks`. A client
declaring the extension then gets a task handle at once and polls for
the result while a queue worker runs the tool; every other client calls
it inline as before. `TaskSupport::Required` declares a tool that runs
only as a task: a call that cannot become one, from a client without the
extension, a `2025-06-18` client, or with `kinetis/mcp-tasks` not
installed, is refused with `-32021` naming the extension. The default,
`TaskSupport::Forbidden`, always runs inline.

## Error handling

A tool that runs and fails returns an ordinary result with
`isError: true`, so an agent sees a failed tool rather than a broken
connection. A failed validation carries every violation (path, code,
message and parameters) for the agent to correct its call. Calling
`quote_shipping` with `"grams": 0` returns:

```{code-block} json
{
    "jsonrpc": "2.0",
    "id": 2,
    "result": {
        "content": [{"type": "text", "text": "{\"errors\":[{\"path\":[\"grams\"],\"code\":\"greater_than\",\"message\":\"must be greater than 0.\",\"parameters\":{\"threshold\":0}}]}"}],
        "isError": true
    }
}
```

Any other exception a tool throws returns the fixed text
`Tool execution failed.`, and the exception goes to the application's
logger (see {doc}`logging`). A resource method that throws answers the
JSON-RPC error `-32603` with the message `Internal error.`, also logged.
No exception message reaches the client.

A tool reports a deliberate refusal by returning
`Kinetis\McpProtocol\ToolResult::error()` itself. The result reaches the
agent unchanged and is not logged, so its text must already be safe for
the client. An `AuthorizationException` message is written for the
client (see {doc}`authorization`), so a tool can catch the denial and
return it:

```{code-block} php
use Kinetis\Authorization\Exception\AuthorizationException;
use Kinetis\Mcp\Attributes\McpTool;
use Kinetis\McpProtocol\ToolResult;

// A method on a tool class whose constructor injects $gate,
// $user (CurrentUserInterface), $postPolicy and $posts.
#[McpTool(name: 'publish_post', description: 'Publish a draft post')]
public function publish(int $id): array|ToolResult
{
    $post = $this->posts->find($id);

    try {
        $this->gate->authorize($this->user, $this->postPolicy->publish(...), $post);
    } catch (AuthorizationException $e) {
        return ToolResult::error($e->getMessage());
    }

    $this->posts->publish($post->id);

    return ['id' => $post->id];
}
```

Problems with the request itself (invalid JSON, an unknown method, an
unregistered tool name or resource URI, a malformed parameter, an
unsupported protocol version, an answer or a `requestState` the server
cannot accept) are JSON-RPC error responses. {doc}`appendix-mcp`'s "Error catalogue" lists
each code, and "HTTP status codes" its status.

## See also

- {doc}`appendix-mcp`: both protocol revisions, headers, errors,
  middleware order and scope disposal.
- {doc}`cli`: `mcp:serve` and discovery.
- {doc}`auth` and {doc}`auth-jwt`: identifying `/mcp` callers.
- {ref}`neuron-remote-mcp`: a Neuron agent using a server's tools over
  HTTP.
- {doc}`middleware`: middleware groups and `CorsMiddleware`.
- {doc}`routing-validation`: the validation tool arguments share with
  HTTP request bodies.
- {doc}`caching`: tools and resources in the compiled cache.
- {doc}`mcp-tasks`: tools run as durable tasks.
- {doc}`mcp-docs`: Kinetis's own documentation as MCP resources and
  bounded page windows, from that package's server or from
  {doc}`orbitron`.
