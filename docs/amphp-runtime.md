# amphp Runtime

`kinetis/amphp-adapter` serves a Kinetis application from amphp's
HTTP/1.1 server on the Revolt event loop. One PHP process serves many
requests at once, each on its own Fiber, with no web server between the
client and PHP. A small supervisor forks one such process per core.
The recommended runtime is the Kinetis HTTP server
({doc}`kinetis-http-server`). The AMPHP runtime uses the same supervisor,
so the requirements, PHP settings, loading of classes before the fork,
database connections and restarts described there apply here unchanged.

The runtime is opt-in: its entrypoint selects it, and runtime detection
never does. Application code does not change.

## Install and run

```{code-block} bash
composer require kinetis/amphp-adapter
vendor/bin/kinetis-amphp
```

`vendor/bin/kinetis-amphp` replaces `public/index.php`. It finds the
project root from Composer's bin directory, reads `.env` and the
environment, binds the listening socket, and forks the server processes.
Each process boots the application through `HttpStartup`, the same boot
`public/index.php` runs, and then serves.

Its PHP versions, platforms, extensions and PHP settings are the
Kinetis HTTP server's, listed with the supervisor's loading of classes
before the fork and the native event loop extension in
{doc}`kinetis-http-server`'s "Install and run".

### The image

The package ships an example image,
`vendor/kinetis/amphp-adapter/Dockerfile`
([source](https://github.com/kinetis-dev/kinetis/blob/main/packages/amphp-adapter/Dockerfile)).
On pinned PHP and Composer images, it installs those extensions for
both MySQL and PostgreSQL (`ext-intl` for `kinetis/i18n` as well), those
PHP settings and the application's dependencies, runs
`kinetis build`, and starts `vendor/bin/kinetis-amphp` with a health
check on `/__kinetis/health`. Its comments name the extensions and
system packages to drop for a database or `kinetis/i18n` the
application does not use. Copy it to the application's root and build
there:

```{code-block} bash
cp vendor/kinetis/amphp-adapter/Dockerfile .
printf 'vendor\n.kinetis-cache\n.env\n' > .dockerignore
docker build -t app .
docker run -p 8080:8080 --env-file .env app
```

## Settings

The supervisor settings in {doc}`kinetis-http-server`'s "Settings" apply,
except `APP_KEEPALIVE_TIMEOUT` and `APP_WRITE_TIMEOUT`, which this
runtime does not read.

Only the supervisor accepts connections. A process that can take one
more asks the supervisor for it, and the supervisor hands each
connection it accepts to the asking process that holds the fewest open,
so long-lived keep-alive connections stay balanced across the
processes and a restarted process fills up first. A process at
`APP_MAX_CONNECTIONS` asks for none, and a connection that no process
can take waits in the kernel's listen backlog until one has room. Each
request runs on its own connection, so the cap also bounds the requests
one process has in flight.

Every new connection passes through the supervisor, one process, and
each server process asks for one connection at a time. That caps the
rate at which new connections are taken. Only new connections pay for
it: clients that open a connection per request (`Connection: close`)
pass through it for every request, while keep-alive clients and a proxy
that pools its upstream connections pass through it once per
connection.

`MAX_BODY_SIZE` bounds request bodies as under every runtime (see
{doc}`runtime-adapters`'s "Request bodies: one contract under every
runtime"). amphp's own body limit is set to twice that value as an outer
defence; `RequestBodyMiddleware` refuses an oversized body first, and a
response sent before the body was read closes the connection.

## Client address and scheme

The server speaks plain HTTP/1.1; terminate TLS in front of it.
`REMOTE_ADDR` is the socket peer, the proxy's address behind one. The
request's scheme is `http` unless that peer is listed in
`TRUSTED_PROXIES` and sends `X-Forwarded-Proto` (see
{doc}`runtime-adapters`'s "Forwarded headers: trust only your edge").

## Database connections

The database driver, pool warm-up and pool sizing are the Kinetis HTTP
server's: see {doc}`kinetis-http-server`'s "Database connections".

## Readiness and health

`GET /__kinetis/health` answers `204` without reaching the application.
A process starts serving only after its application has booted and its
pool is open, so an answer means the process that was handed the
connection is ready.

The supervisor binds the socket before any process boots, so a TCP
connect succeeds before anything is ready: the connection waits in the
backlog until a process that serves asks for it. Probe the health
route, not the port.

## Signals, draining and restarts

`SIGTERM` or `SIGINT` to the supervisor stops the server:

1. The supervisor stops handing out connections, closes its listening
   socket and sends `SIGTERM` to every server process. From then on the
   kernel refuses a new connection instead of queueing it for a process
   that will not accept it.
2. Each process lets in-flight requests run for up to
   `APP_SHUTDOWN_TIMEOUT` seconds, then disposes the application and its
   pools, and exits. A query still running then gets the driver's
   "outcome unknown" failure, and its client's connection is closed
   without a response.
3. The supervisor waits for the processes and kills one still running
   five seconds after the timeout. It exits with status `0` when every
   process exited on its own, and `1` when it had to kill one.

A server process signalled directly with `SIGTERM` or `SIGINT` drains
the same way. Another `SIGTERM` or `SIGINT` while a process drains, such
as the supervisor's after Ctrl-C signals the whole process group, does
not cut the drain short. A server process whose supervisor goes away
without stopping it, killed or ended by a signal it does not handle,
finds its channel to the supervisor closed while it waits for a
connection, and drains and exits the same way.

The supervisor restarts a server process as {ref}`supervisor-restarts`
describes.

## Streaming

A `StreamedResponse`, an `EventStream` included, is sent as its emitter
writes it: the status and headers first, then each write, chunked on a
connection kept open and ended by closing the connection otherwise. The
server speaks HTTP/1.1 only; it neither upgrades to nor accepts HTTP/2.

Every request runs on one Fiber, taken from a pool of Fibers parked
between requests. Dispatch, a streamed response's emitter and the
release of its request scope all run on that Fiber, so an entity manager
or a transaction opened while the request was dispatched also serves its
emitter. The Fiber parks for another request only once the request
scope is released: after dispatch for a buffered response, after the
body ends for a streamed one. The pool grows to the most requests in
flight at once, which `APP_MAX_CONNECTIONS` bounds.

Up to 64 KiB of a body wait between the emitter and the connection. Past
that, a write waits until the client has taken more, so a client that
reads slowly holds its own emitter, not the process's memory. Writes
reach the client in the order they were made.

amphp closes a connection whose streamed body stays silent for 30
seconds; the same timeout closes a kept-alive connection idle between
requests. An event stream's heartbeat (every 15 seconds by default)
keeps a waiting stream open. An emitter of your own that can wait longer
than that writes something meanwhile.

A client that leaves is seen once amphp has closed its connection, which
a write that fails on it does: the emitter's next write throws
`ClientGoneException`, which the adapter records at `info`. An emitter
that fails closes the connection before the body is complete, so the
client receives a truncated body, never one that looks finished, and
the failure is logged.

A `HEAD` request, or a `1xx`, `204` or `304` status, gets the stream's
head with no body, and its scope is released without running the
emitter. A streamed response a middleware replaced with its own answer
never reaches the adapter: its scope is released on the loop's next turn
with a warning, or, when it is caught in a reference cycle, once PHP's
cycle collector reclaims it (see {doc}`container`).

## What runs differently

Requests overlap in one process. Code that is correct under FrankenPHP
because one request runs at a time per thread can break here:

- **Request data in shared state.** A static, an application-scoped
  service or a global middleware property that holds one request's data
  is read and overwritten by every other request in flight. Request data
  belongs in the request scope (see {doc}`container`).
- **Output.** `header()`, `setcookie()`, `http_response_code()` and
  `echo` never reach the client. Output goes to the process's standard
  output, which is the container log.
- **Output buffers.** The output-buffer stack is one per process.
  `kinetis/views-php`, `kinetis/views-latte` and `kinetis/views-twig`
  (with Twig's default `use_yield: false`) render inside `ob_start()`. A
  template that suspends (a lazy relation, an HTTP call, a `Timer`) while
  another request renders mixes or loses output, so pass templates data
  that is already loaded. Twig with `use_yield: true` renders without a
  buffer of its own, when every extension in use supports it.
- **Blocking calls.** `sleep()`, a hand-built `PDO` or `mysqli` handle,
  `curl_exec()` and blocking file reads stop every request in the
  process, not one. {doc}`concurrency`'s "When the overlap is real" lists
  what yields.
- **Fatal errors.** A fatal error in one request, such as exhausting
  `memory_limit`, `exit()` or a stack overflow, ends the process and
  every request in flight on it, up to `APP_MAX_CONNECTIONS`. The
  supervisor restarts the process. Under FrankenPHP the same fault costs
  one request.
- **Garbage collection.** Kinetis does not run a full cycle collection
  after each request, which would pause every request in flight; PHP's
  own collector runs when its buffer fills.
- **`HEAD`.** As under every runtime, a `HEAD` request reaches only a
  route declared for `HEAD`. amphp sends such a route's headers without
  its body. A `Content-Length` the route declares is sent as declared, so
  a route can answer with the `GET` length over an empty body; without
  one, the length of the body it returned is sent.

Telemetry is per request: OpenTelemetry context is Fiber-bound, and a
request span starts from the request's own trace headers, never from
whatever an earlier request left on a reused Fiber.

## See also

- {doc}`runtime-adapters`: the other runtimes and the settings every
  runtime shares.
- {doc}`concurrency`: what overlaps inside one request.
- {doc}`kinetis-http-server`: the recommended runtime, and the supervisor
  both runtimes share.
- {doc}`performance-tuning`: sizing the database pool.
