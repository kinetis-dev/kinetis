# Broadcasting

````{note}
Not part of core. Install it separately:

```{code-block} sh
composer require kinetis/broadcasting
```
````

Real-time updates through a hub this application publishes to and
authorizes subscribers for. Three drivers, selected by
`BROADCAST_DRIVER`:

- **`pusher`** — the Pusher Channels wire protocol, which Soketi,
  [Laravel Reverb](https://reverb.laravel.com/), and Pusher's own hosted
  service implement identically; only the host, port, and TLS setting
  differ between them. Clients: pusher-js or Laravel Echo.
- **`mercure`** — a [Mercure](https://mercure.rocks/) hub, standalone
  (`dunglas/mercure` 1.1) or the one FrankenPHP embeds. Client: Laravel
  Echo 2's Mercure connector.
- **`centrifugo`** — a [Centrifugo](https://centrifugal.dev/) v6 server.
  Client: centrifuge-js.

Nothing here runs a WebSocket or event-stream server, and nothing tracks
presence — Kinetis stays an HTTP framework, and connections and members
live in the hub. This package handles the two things an HTTP process
does in a broadcasting setup: publishing an event to the hub, and
answering the request a client makes before it may receive a private or
presence channel. Every driver publishes over
`kinetis/revolt-http-client`, so publishing suspends the calling Fiber
rather than blocking the worker while the hub accepts the event.

## Sending an event

Two shapes, both reaching `Kinetis\Broadcasting\BroadcasterInterface`
underneath — a controller or a `#[Listener]` method constructor-injects
`Kinetis\Broadcasting\Broadcaster`:

```{code-block} php
use Kinetis\Broadcasting\Broadcaster;

final readonly class TrackShipment
{
    public function __construct(private Broadcaster $broadcaster) {}

    public function markShipped(string $orderId): void
    {
        // ... update the order ...

        $this->broadcaster->broadcast('private-orders.' . $orderId, 'order.shipped', [
            'status' => 'shipped',
        ]);
    }
}
```

Or describe an event once and broadcast it by value — implement
`Kinetis\Broadcasting\ShouldBroadcast` on the DTO your own code
already dispatches:

```{code-block} php
use Kinetis\Broadcasting\ShouldBroadcast;

final readonly class OrderUpdated implements ShouldBroadcast
{
    public function __construct(
        private string $orderId,
        private string $status,
    ) {}

    public function broadcastOn(): array
    {
        return ["private-orders.{$this->orderId}"];
    }

    public function broadcastAs(): string
    {
        return 'order.updated';
    }

    public function broadcastWith(): array
    {
        return ['status' => $this->status];
    }
}

$broadcaster->event(new OrderUpdated($orderId, 'shipped'));
```

`Broadcaster::event()` calls
`Kinetis\Broadcasting\BroadcasterInterface`'s `broadcast()` once
per channel `broadcastOn()` names, with `broadcastAs()`'s event name and
`broadcastWith()`'s payload.

`ShouldBroadcast` is not wired into `Kinetis\Events\EventDispatcher`
automatically — unlike `Kinetis\Events\ShouldQueue` (checked per
listener, inside a dispatch loop already built for it), whether an event
broadcasts is a per-event concern with no natural hook in that loop.
Call `Broadcaster::event()` explicitly, typically from inside the
`#[Listener]` method that would otherwise dispatch a queued job for the
same event.

(what-a-trigger-outcome-means)=
### What a publish outcome means

Each driver sends one request per channel. `broadcast()` returns once
the hub answered `2xx` — for Centrifugo, a `2xx` whose body carries no
`error` — meaning the event was accepted for fan-out. It is not a
delivery receipt: nothing here waits for, or hears about, a subscriber.

| Driver | Request | What subscribers receive |
| --- | --- | --- |
| `pusher` | `POST /apps/{id}/events`, signed | the event name and payload, through the client library |
| `mercure` | form `POST` to the hub with `topic`, `data`, and `private=on` for a `private-*`/`presence-*` channel, under a publisher token valid for 60 seconds | `data` is `{"channels": [channel], "event": ..., "payload": ...}`, the envelope Echo's connector dispatches |
| `centrifugo` | `POST /api/publish` with `X-API-Key` | the publication data `{"event": ..., "payload": ...}` |

`BROADCAST_TIMEOUT` is the whole budget for one publish, 30 seconds by
default. Running past it, losing the connection, or meeting a non-2xx
status raises `Kinetis\RevoltHttpClient\Exception\HttpRequestException`,
the classified failure every call through `kinetis/revolt-http-client`
raises; {doc}`revolt-http-client`'s "When a request fails" is the
authority for what each `category` means. Centrifugo reports some
refusals, an unknown namespace among them, as a `200` carrying `error`;
the driver reads the body and raises
`Kinetis\Broadcasting\Exception\BroadcastingException` naming the
error code and message.

Two of those categories leave the outcome unknown. A `Timeout` or a
`Transport` failure means no complete answer arrived, and the hub may
have accepted the event before the answer was lost. Each driver makes
one wire attempt and never repeats it, so re-sending the same event
after either failure can fan it out twice.

A channel name outside the channel-name grammar (below) raises before
anything reaches the wire —
`Kinetis\Broadcasting\Exception\InvalidPusherProtocolValueException`
from the Pusher and Mercure drivers, `BroadcastingException` from the
Centrifugo driver, which also refuses `#`. A hub can accept names no
conforming subscription could ever be authorized for, so each driver
enforces the grammar itself, holding a publish and the auth endpoint
below to the same rule. An unencodable payload raises PHP's own
`JsonException`, also before a request.

`Broadcaster::event()` publishes the channels `broadcastOn()` names in
order and catches nothing, so the first channel that fails ends the
call and the channels after it are never attempted.

## Authorizing private and presence channels

A client receiving a `private-*` or `presence-*` channel first asks
`POST /broadcasting/auth` — every supported client library does this
without being told to. Installing this package is the entire
registration: the route is discovered the same way any
`Kinetis\Http\Routing\RouteDiscovery`-found controller is, and every
`#[BroadcastChannel]` method is itself part of the AOT cache — see
{doc}`caching`. What the request and answer look like depends on the
driver (see "The auth request each client sends", below); the
authorizers are the same for every driver.

Authorize a channel with one attributed method:

```{code-block} php
use Kinetis\Broadcasting\Attributes\BroadcastChannel;
use Kinetis\Http\CurrentUserInterface;

final class OrderChannels
{
    // Your own repository, resolved through the container.
    public function __construct(private OrderRepository $orders) {}

    #[BroadcastChannel('orders.{orderId}')]
    public function authorizeOrder(CurrentUserInterface $user, string $orderId): bool
    {
        return $this->orders->belongsTo($orderId, $user->id());
    }
}
```

`{orderId}` matches one whole channel-name segment and never crosses a
`.` — the pattern names the channel **without** its
`private-`/`presence-` prefix, since the prefix only selects which kind
of grant gets built, not which pattern applies. Applications use these
Kinetis names everywhere, with every driver: `orders.{orderId}` in the
attribute and `private-orders.42` when publishing. A method's
parameters must be: an optional leading
`CurrentUserInterface`, then exactly one `string` parameter per
placeholder, named to match, in order — a mismatch throws
`InvalidChannelAuthorizerException` at registration, not the first time
a client happens to hit it.

Returning `true` authorizes a **private** channel; anything else
refuses it. Returning an `array` authorizes a **presence** channel, and
the array becomes that member's presence data — every other member sees
it, so it's the right place for a display name or avatar, not sensitive
data:

```{code-block} php
#[BroadcastChannel('team.{teamId}')]
public function authorizeTeam(CurrentUserInterface $user, string $teamId): array
{
    return ['user_id' => (string) $user->id(), 'user_info' => ['name' => $this->users->nameFor($user->id())]];
}
```

Presence data **requires** a non-empty string `user_id` (at most 128
bytes) — `user_info` and anything else are optional — and the whole
array must encode to at most 1024 bytes of JSON. The rule is the Pusher
protocol's, applied to every driver so each one receives a member
identity. A result missing this, or exceeding either limit, is never
granted: the subscription is refused the same way a `false`
private-channel result is, not a server error.

A channel name must match the channel-name grammar: an optional leading
`#` followed by one or more of `-a-zA-Z0-9_=@,.;`. A name outside it
never runs application authorization code at all. A guarded channel
with no authorizer registered for it is refused.

The leading `CurrentUserInterface` parameter decides whether the channel
requires an identity. Declaring it means the request must carry a
`CurrentUserInterface` on its scope — published by middleware in the
`broadcasting` group, below — and a request without one is refused
before the method runs. Omitting it
means the method authorizes from its own context, so an authorizer can
admit an anonymous request, or one identified by something
other than a logged-in user (an invite token, a signed link, a tenant
resolved from the host). A `private-`/`presence-` prefix selects which
grant gets built; it does not by itself impose an application login.
What a channel requires is whatever its authorizer checks.

Authorizers run on the request's own Fiber, one channel after another,
so an authorizer that reads through the ORM or a transaction works as
it does in a controller.

### The auth request each client sends

The body is bounded by `RequestBodyMiddleware` (see {doc}`middleware`)
before the endpoint runs, so an oversized request — with or without an
honest `Content-Length` — gets a `413` before the endpoint sees
anything. Under `BROADCAST_DRIVER=null` the endpoint answers `404`.

**Pusher.** One channel per request, as
`application/x-www-form-urlencoded` fields `socket_id` and
`channel_name`, which `RequestBodyMiddleware` has parsed into
`getParsedBody()`. `socket_id` must be a pair of digit runs joined by a
dot (`1234.5678`) and `channel_name` must match the grammar; either
failing is `422`, as are missing fields and a channel carrying neither
prefix. The answer is the signed `auth` (and, for a presence channel,
`channel_data`, the exact bytes the signature covers). A refusal or a
channel with no authorizer is `403`; an authorizer needing an identity
the request lacks is `401`. `PusherBroadcaster` enforces the same
grammar on its own public signing methods, so a direct call is held to
the same rule.

**Mercure (Laravel Echo).** One request names every channel the page
holds, public ones included, as JSON:

```{code-block} json
{"channel_names": ["private-orders.42", "presence-team.7", "lobby"]}
```

At most 100 names. The answer is `200` with one entry per distinct name,
`"denied": true` on each refused one, and the token lifetime:

```{code-block} json
{"channel_names": [{"name": "private-orders.42", "denied": true}, {"name": "presence-team.7"}, {"name": "lobby"}], "expires_in": 300}
```

A refusal, a missing authorizer, a missing identity, and a name outside
the grammar are all `"denied": true` on that channel alone: Echo drops
every channel of a batch answered `4xx`, so only a body that is not this
shape is `422`. A public name needs no grant and is never denied.

Every answer, even one granting nothing, sets the subscriber cookie
(`__Secure-mercure_access_token` by default): an RFC 9068 access token
whose `aud` is `BROADCAST_MERCURE_PUBLIC_URL` and whose
`authorization_details` grant `subscribe` on exactly the allowed
channels. An allowed presence channel also grants the hub's subscription
topics for that channel, which carry join and leave events and the
member list, with the member's presence data as their payload; denied
channels appear nowhere in the token. The cookie is `HttpOnly`,
`Secure`, `SameSite=Lax`, `Path=/`, host-only (no `Domain`), and expires
with the token. Each answer replaces the previous cookie, so each
request must name every channel the page still wants — which is what
Echo sends, again at 80% of `expires_in`.

```{code-block} js
import Echo from 'laravel-echo';

window.Echo = new Echo({
    broadcaster: 'mercure',
    host: '/.well-known/mercure', // the hub, on this application's own host
});

Echo.private(`orders.${orderId}`).listen('.order.shipped', (payload) => { /* ... */ });
```

Events arrive under the name `broadcastAs()` gave them, so listen with
a leading `.` to skip Echo's namespace prefix, as with Pusher. When
Echo rebuilds its event stream (a channel joined or left, or a token
refresh that changed the grants), presence members briefly leave and
rejoin.

**Centrifugo (centrifuge-js).** Centrifugo names a private channel
`$private:x` and a presence one `$presence:x`; the driver maps
`private-x` and `presence-x` to them when publishing, and back when
authorizing, and leaves a public name unchanged. The client asks for one
channel per request, as JSON `{"channel": "$private:orders.42"}`, and
receives `{"token": "..."}`: a subscription token whose `sub` is the
request's user id (`""` when anonymous), whose `channel` is that
channel, and, for a presence channel, whose `info` is the presence
data. A refusal or a channel with no authorizer is `403`, an authorizer
needing an identity the request lacks is `401`, and any other body —
not JSON, a public channel, a name outside the grammar or carrying
`#` — is `422`.

`POST /broadcasting/connection-token` returns `{"token": "..."}`, the
connection token, whose `sub` is the request's user id or `""`. It sits
in the same `broadcasting` group and answers `404` under any other
driver.

```{code-block} js
import { Centrifuge, UnauthorizedError } from 'centrifuge';

const token = async (url, body) => {
    const response = await fetch(url, {
        method: 'POST',
        credentials: 'include',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(body),
    });
    if (response.status === 401 || response.status === 403) throw new UnauthorizedError('');
    if (!response.ok) throw new Error(`token request failed: ${response.status}`);
    return (await response.json()).token;
};

const centrifuge = new Centrifuge('wss://realtime.example/connection/websocket', {
    getToken: () => token('/broadcasting/connection-token', {}),
});
const orders = centrifuge.newSubscription(`$private:orders.${orderId}`, {
    getToken: (ctx) => token('/broadcasting/auth', { channel: ctx.channel }),
});
orders.on('publication', ({ data }) => { /* data.event, data.payload */ });
orders.subscribe();
centrifuge.connect();
```

`UnauthorizedError` stops centrifuge-js from retrying a refusal; any
other failure is retried.

### Presence

Presence state lives in the hub; this package only grants membership
and its data.

| | Pusher | Mercure | Centrifugo |
| --- | --- | --- | --- |
| Member data | signed `channel_data` | `payload` of the presence grant | `info` of the subscription token |
| Join and leave | `pusher:member_added`/`member_removed` | subscription events on the hub's subscription topics | `join`/`leave` pushes |
| Current members | `pusher:subscription_succeeded` | the hub's subscriptions API, which Echo reads on join | Centrifugo's presence API |
| Hub setting | none | `subscriptions` | `presence`, `join_leave`, `force_push_join_leave` on the `presence` namespace |
| Join and leave seen by | members | holders of a presence grant for that channel | the channel's subscribers |

### Securing the endpoint

The endpoints' own middleware is the `broadcasting` middleware group,
which `BroadcastAuthController` references with
`#[Middleware('@broadcasting')]` like any route references a group (see
{doc}`middleware`); `POST /broadcasting/auth` and
`POST /broadcasting/connection-token` both carry it. It is route
middleware, resolved from each request's own scope, so authentication
attached here runs on these routes and nowhere else — which is what
lets `kinetis/auth` and `kinetis/auth-jwt` stay route-only. Two layers,
in the order they run:

1. **`Origin` validation, always on.** `BroadcastOriginMiddleware` is
   this package's permanent member of the group, at priority `100`. A
   request passes it three ways: carrying no `Origin` header at all (any
   non-browser client — a server-side test, curl, a native app),
   carrying the request's own `scheme://authority` (a page this same
   application serves, which needs no configuration), or carrying an
   exact match from `BROADCAST_ALLOWED_ORIGINS` — a comma-separated
   list, empty by default, for a front end served from a different host
   than the endpoint. Any other origin is `403`, settled before the rest
   of the group and the controller run.

   ```{code-block} text
   :caption: .env
   BROADCAST_ALLOWED_ORIGINS=https://app.example,https://admin.example
   ```

   Both sides of the comparison are exact strings: an `Origin` is
   `scheme://host[:port]` with no path, no trailing slash and no default
   port, which is the form the request URI's own scheme and authority
   already carry. `https://app.example` and `http://app.example`, or
   `app.example` and `app.example:8080`, are different origins. Behind a
   TLS-terminating proxy, the scheme half of that comparison is the one
   `TRUSTED_PROXIES` decides (see {doc}`config`) — a deployment that
   does not name its edge sees `http` where the browser sends `https`,
   and has to list the origin explicitly.

   ```{note}
   **This setting admits the origin at this route only; it is not a CORS
   policy.** A browser posting here from another origin also has to be
   admitted by the application's global `CorsMiddleware` — that origin
   on its allow list, with `allowCredentials` and the `Authorization`
   header configured for whatever the client sends — or the browser
   discards the response before the page ever reads it. Listing an
   origin here and nowhere else is not enough. See {doc}`middleware`.
   ```

2. **Your own authentication, via `#[AsMiddlewareGroup('broadcasting')]`.**
   Declare membership on the middleware class and it joins the
   endpoint's pipeline at the attribute's default priority `50` — after
   the origin check at `100`. Because the group resolves from the
   request's scope, a thin subclass is the whole integration, and the
   `CurrentUserInterface` it publishes is what an authorizer declaring
   that parameter receives:

   ```{code-block} php
   use Kinetis\Auth\BearerAuthMiddleware;
   use Kinetis\Http\Attributes\AsMiddlewareGroup;

   #[AsMiddlewareGroup('broadcasting')]
   final readonly class BroadcastAuthMiddleware extends BearerAuthMiddleware {}
   ```

   `kinetis/auth-jwt`'s middleware takes the same shape — its keys live
   on the `JwtAuthenticator` registered at boot, so the subclass is
   empty here too; see {doc}`auth-jwt`:

   ```{code-block} php
   use Kinetis\AuthJwt\JwtAuthMiddleware;
   use Kinetis\Http\Attributes\AsMiddlewareGroup;

   #[AsMiddlewareGroup('broadcasting')]
   final class BroadcastJwtAuthMiddleware extends JwtAuthMiddleware {}
   ```

An application whose channel authorizers are all anonymous adds nothing:
the group already exists wherever this package is installed, and a
request carrying no identity reaches an authorizer that declares no
`CurrentUserInterface`. There is no identity guard on this endpoint —
what a channel requires is whatever its own authorizer checks.

### Pattern grammar and conflicts

A pattern is dot-separated segments. Each segment is either one literal
or exactly one whole `{name}` placeholder — `orders`, `{orderId}`,
`orders.{orderId}.items`. A placeholder sharing its segment with literal
text (`order-{id}`), two placeholders in one segment (`{a}-{b}`), a
stray brace, an empty segment, and a placeholder name used twice in one
pattern (`orders.{id}.{id}`) are all rejected where the pattern is
parsed, so a malformed pattern fails at registration or when a compiled
cache is hydrated, never at match time.

Two patterns conflict when some channel name could match both: they have
the same segment count, and at every position either both hold the same
literal or at least one holds a placeholder. Registering the second one
throws `InvalidChannelAuthorizerException` (or the classified
cache-artifact exception when hydrating a compiled cache), whichever
order the two arrive in. So each of these pairs is rejected:

- `orders.admin` and `orders.{orderId}` — the literal segment satisfies
  the placeholder.
- `orders.{orderId}` and `orders.{id}` — the same template under a
  different placeholder name.
- `orders.{orderId}` and `{scope}.admin` — they cross at
  `orders.admin`.

Patterns that no channel name can share coexist. `orders.{orderId}` and
`team.{teamId}` hold unequal literals in their first segment;
`orders.{orderId}` and `lobby` have different segment counts.

There is no precedence between two authorizers, and no fallthrough from
a denial to a broader pattern: at most one pattern claims any channel
name, and its authorizer's answer is the answer. A channel that needs a
special case for one name handles it inside a single authorizer:

```{code-block} php
#[BroadcastChannel('orders.{orderId}')]
public function authorizeOrder(CurrentUserInterface $user, string $orderId): bool
{
    if ($orderId === 'admin') {
        return $this->users->isAdmin($user->id());
    }

    return $this->orders->belongsTo($orderId, $user->id());
}
```

The alternative is to give the two cases channel names that cannot
collide — `orders.{orderId}` and `orders-admin.{view}` — which the same
rule then keeps apart on its own.

## Configuring

`BROADCAST_DRIVER` defaults to `null` — `Kinetis\Broadcasting\NullBroadcaster`,
a silent no-op, the same "sensible default nobody has to opt into"
pattern `CacheInterface` → `NullSimpleCache` already establishes; both
broadcasting routes answer `404` under it. `pusher`, `mercure` and
`centrifugo` each require their own keys below — validated and the
driver built at worker boot, not lazily, so a misconfiguration fails
before the first request rather than on whichever one happens to
broadcast first. One driver is active per application. Every driver key
is `Config::scopedKey()`-scoped for named connections:
`BROADCAST_KEY` + `notifications` → `BROADCAST_NOTIFICATIONS_KEY`.

`BROADCAST_ALLOWED_ORIGINS` is the one key no driver reads: it belongs
to the endpoints' own origin check above, so it applies whichever
driver is configured and takes no connection scope.

`BROADCAST_TIMEOUT` bounds one publish, in seconds, for every driver,
and must be above zero. A non-positive value fails at worker boot and
names the scoped key. It defaults to 30, the HTTP client's own default
budget, which is rarely what a request-path publish wants: a hub that
stops answering holds the request for that long. The deadline belongs
to the package, so each driver's `fromConfig()` applies it even to an
`Http` the caller injects; construct the driver directly to keep a
client exactly as configured.

### Pusher, Soketi, Reverb

```{code-block} text
BROADCAST_DRIVER=pusher
BROADCAST_APP_ID=your-app-id
BROADCAST_KEY=your-key
BROADCAST_SECRET=your-secret
BROADCAST_HOST=soketi.example.com
BROADCAST_PORT=6001
BROADCAST_TLS=false
BROADCAST_TIMEOUT=2.0
BROADCAST_ALLOWED_ORIGINS=https://app.example
```

`BROADCAST_APP_ID`, `BROADCAST_KEY` and `BROADCAST_SECRET` are
required. `BROADCAST_HOST` defaults to `api.pusherapp.com`, with port
`443` and TLS on. There is no cluster selector: a Pusher account outside
the default cluster reaches its own hostname only when `BROADCAST_HOST`
is set to it explicitly — `api-eu.pusher.com` for the `eu` cluster, and
so on for the cluster the account's dashboard names.

### Mercure

```{code-block} text
BROADCAST_DRIVER=mercure
BROADCAST_MERCURE_URL=http://mercure/.well-known/mercure
BROADCAST_MERCURE_PUBLIC_URL=https://app.example/.well-known/mercure
BROADCAST_MERCURE_JWT_SECRET=at-least-32-bytes-shared-with-the-hub
BROADCAST_MERCURE_JWT_ISSUER=https://app.example
BROADCAST_TIMEOUT=2.0
```

| Key | Default | |
| --- | --- | --- |
| `BROADCAST_MERCURE_URL` | *(required)* | The hub URL this application publishes to; also the publisher token's `aud`. |
| `BROADCAST_MERCURE_PUBLIC_URL` | `BROADCAST_MERCURE_URL` | The hub URL browsers open; the subscriber token's `aud`, and the path presence grants are built from. |
| `BROADCAST_MERCURE_JWT_SECRET` | *(required)* | The HS256 key, at least 32 bytes; the hub verifies publisher and subscriber tokens with it. |
| `BROADCAST_MERCURE_JWT_ISSUER` | *(required)* | The tokens' `iss`; must be the hub's trusted issuer. |
| `BROADCAST_MERCURE_COOKIE_NAME` | `__Secure-mercure_access_token` | The subscriber cookie, which must be the hub's own cookie name. |
| `BROADCAST_MERCURE_TOKEN_TTL` | `300` | Seconds a subscriber token and its cookie live. Echo re-authorizes at 80% of it, so it also bounds how long a revoked grant keeps working. |

The hub takes the same secret for both roles and trusts the same issuer.
With the `dunglas/mercure` image:

```{code-block} text
MERCURE_PUBLISHER_JWT_KEY=at-least-32-bytes-shared-with-the-hub
MERCURE_SUBSCRIBER_JWT_KEY=at-least-32-bytes-shared-with-the-hub
MERCURE_TRUSTED_ISSUERS=https://app.example
MERCURE_EXTRA_DIRECTIVES=subscriptions
```

FrankenPHP embeds the same hub; enable it in the application's own
site block:

```{code-block} text
:caption: Caddyfile
mercure {
    issuer https://app.example {
        publisher {
            jwt {env.MERCURE_JWT_SECRET}
        }
        subscriber {
            jwt {env.MERCURE_JWT_SECRET}
        }
    }
    subscriptions
}
```

- **`subscriptions`** makes the hub publish subscription events and
  serve the subscriptions API, which presence channels rely on for join
  and leave events and the member list.
- **Two audiences.** The hub checks each token's `aud` against the URL
  the request reached: the publisher token against
  `BROADCAST_MERCURE_URL`, the cookie against the public URL the browser
  opened. Set `BROADCAST_MERCURE_PUBLIC_URL` when the two differ — an
  internal service name for publishing, the public host for browsers —
  or pin one value on the hub with `resource_identifier
  https://app.example/.well-known/mercure` (in
  `MERCURE_EXTRA_DIRECTIVES` or the `mercure` block) and set both keys
  to it.
- **Same host.** The cookie is host-only, so the browser sends it to the
  hub only when the hub is served from the application's own host —
  FrankenPHP's embedded hub, or the hub proxied under
  `/.well-known/mercure` on the same host. There is no `Domain` option.
- **Plain HTTP.** A `__Secure-` cookie is stored only over HTTPS (and on
  `localhost`). A development setup on plain HTTP under another host name
  needs an unprefixed name set on both sides:
  `BROADCAST_MERCURE_COOKIE_NAME=mercureAuthorization` here and
  `cookie_name mercureAuthorization` on the hub.
- **Public channels.** Echo calls the auth endpoint before subscribing,
  even for public channels only, so its subscribers always carry a
  cookie and the hub's `anonymous` directive is not needed. A client that
  subscribes without calling the endpoint needs `anonymous` for public
  channels.
- **Size.** The hub accepts at most 100 topics per token, and each
  presence channel takes two. A browser keeps a cookie of at most about
  4 KB: with short channel names that is about 20 private or 10 presence
  channels per page, fewer with larger presence data. Beyond that the
  browser drops the cookie and the page's guarded channels stop
  receiving.

### Centrifugo

```{code-block} text
BROADCAST_DRIVER=centrifugo
BROADCAST_CENTRIFUGO_URL=http://centrifugo:8000
BROADCAST_CENTRIFUGO_API_KEY=your-api-key
BROADCAST_CENTRIFUGO_TOKEN_SECRET=at-least-32-bytes-shared-with-centrifugo
BROADCAST_TIMEOUT=2.0
```

| Key | Default | |
| --- | --- | --- |
| `BROADCAST_CENTRIFUGO_URL` | *(required)* | The server API base URL; publishing posts to `api/publish` under it. |
| `BROADCAST_CENTRIFUGO_API_KEY` | *(required)* | Sent as `X-API-Key`, to that URL only. |
| `BROADCAST_CENTRIFUGO_TOKEN_SECRET` | *(required)* | The HS256 key for connection and subscription tokens, at least 32 bytes. |
| `BROADCAST_CENTRIFUGO_TOKEN_TTL` | `300` | Seconds a connection or subscription token lives. centrifuge-js asks for a new one as it expires, so it also bounds how long a revoked grant keeps working. |

The matching Centrifugo configuration declares the two namespaces the
driver maps to, with presence on the `presence` one, and lets clients
subscribe to public channels:

```{code-block} json
:caption: config.json
{
  "client": {
    "token": { "hmac_secret_key": "at-least-32-bytes-shared-with-centrifugo" },
    "allowed_origins": ["https://app.example"]
  },
  "http_api": { "key": "your-api-key" },
  "channel": {
    "without_namespace": {
      "allow_subscribe_for_client": true,
      "allow_subscribe_for_anonymous": true
    },
    "namespaces": [
      { "name": "private" },
      { "name": "presence", "presence": true, "join_leave": true, "force_push_join_leave": true }
    ]
  }
}
```

A `$`-prefixed channel requires a subscription token, so `$private:` and
`$presence:` channels are reachable only through the auth endpoint.
Publishing to a namespace the configuration does not declare is refused
with error `102`, which the driver raises.
