# amphp Runtime

`kinetis/amphp-adapter` serves a Kinetis application from amphp's
HTTP/1.1 server on the Revolt event loop. One PHP process serves many
requests at once, each on its own Fiber, with no web server between the
client and PHP. A small supervisor forks one such process per core.
The recommended runtime is the Kinetis HTTP server
({doc}`native-http-server`), which runs under the same supervisor; the
PHP settings, the loading of classes before the fork and the database
pool described here apply to both.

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

It runs on PHP `>=8.5 <8.7`, on Linux or macOS, and needs:

- `ext-pcntl`, `ext-posix` and `ext-sockets`, for the supervisor;
- on PHP 8.5, `ext-event`, required once a process can hold about 1000
  file descriptors, which the default settings allow: every client
  connection is a descriptor the process's loop watches,
  `APP_MAX_CONNECTIONS` defaults to 1000, and the database pool and
  other clients add their own. PHP 8.6 needs no extension for this (see
  {doc}`runtime-adapters`'s "Install `ext-event`"), and neither does
  the native event loop extension on either version (see
  {doc}`event-loop-extension`).

The database extensions follow the database:

- MySQL: `ext-mysqli` for the native driver the runtime selects, and
  `ext-pdo_mysql` for the `migrate*` commands, which always use PDO
  ({doc}`migrations`);
- PostgreSQL: `ext-pgsql` (with the `ext-sockets` the supervisor
  already needs) for the native driver, and `ext-pdo_pgsql` for the
  `migrate*` commands.

(php-settings)=

### PHP settings

The server runs as CLI PHP, whose defaults leave opcache and the JIT
off, so every request compiles its scripts and runs without the JIT.
The server processes inherit the supervisor's settings; there is no
per-worker setting. Set these in `php.ini` or a `conf.d` file:

```{code-block} ini
opcache.enable=1
opcache.enable_cli=1
opcache.validate_timestamps=0
opcache.memory_consumption=192
opcache.interned_strings_buffer=16
opcache.max_accelerated_files=20000
opcache.jit=tracing
opcache.jit_buffer_size=64M
```

Leave `opcache.save_comments` at its default: Kinetis reads attributes
and docblocks. With `opcache.validate_timestamps=0` PHP never rechecks a
script on disk, so restart the server after every deploy. The example
image below sets all of the above.

The tracing JIT (`opcache.jit=tracing`) is the fastest setting.

The supervisor logs one warning at start, before it forks, when opcache
is not running for the CLI (`opcache.enable_cli=1`) or when the JIT is
off (`opcache.jit=tracing` with a non-zero `opcache.jit_buffer_size`).
It never refuses to start.

(opcache-warmup)=

### Loading classes before the fork

Before it forks, the supervisor autoloads every class in the Composer
classmap. Their scripts are compiled into opcache's shared memory once,
and every server process starts with them instead of compiling them
itself. This is on by default (`APP_OPCACHE_WARMUP=true`) and skipped
when opcache is not running. A class whose file lies under a `tests`,
`Tests`, `testing` or `Testing` directory is skipped. A class that
throws while it loads, such as one extending a class from a package
that is not installed, counts as failed. The supervisor logs one line
with the loaded and failed counts.

The classmap lists every class only when the autoloader is optimized
(`composer dump-autoload -o`, or `--classmap-authoritative` as the
example image installs). Without that, only the classes of `classmap`
autoload rules load. Size `opcache.memory_consumption`,
`opcache.interned_strings_buffer` and `opcache.max_accelerated_files`
for the whole classmap, and install production dependencies with
`--no-dev`.

A compile-time fatal error in any classmap class, such as a vendor
class the application never uses whose method signature is
incompatible with its parent, cannot be caught and fails the boot. Set
`APP_OPCACHE_WARMUP=false` to load classes on first use again.

### The image

The package ships an example image,
`vendor/kinetis/amphp-adapter/Dockerfile`
([source](https://github.com/kinetis-dev/kinetis/blob/main/packages/amphp-adapter/Dockerfile)).
On pinned PHP and Composer images, it installs the extensions above for
both MySQL and PostgreSQL (`ext-intl` for `kinetis/i18n` as well), the
PHP settings above and the application's dependencies, runs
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

| Variable | Default | Meaning |
|---|---|---|
| `APP_HOST` | `0.0.0.0` | Address the listening socket binds |
| `APP_PORT` | `8080` | Port the listening socket binds |
| `APP_CORES` | `1` | Server processes to fork |
| `APP_MAX_CONNECTIONS` | `1000` | Client connections one process holds open at once |
| `APP_SHUTDOWN_TIMEOUT` | `20` | Seconds a process waits for in-flight requests after `SIGTERM` or `SIGINT` |
| `APP_OPCACHE_WARMUP` | `true` | Load the classmap's classes into opcache before the fork ({ref}`opcache-warmup`) |

`APP_CORES=1` still forks one server process, so a crashed process is
restarted the same way as with several. Set `APP_CORES` to the CPUs the
container may use.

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

The entrypoint sets `KINETIS_RUNTIME=resident-event-loop`. With `DB_DRIVER=auto` that
selects the native non-blocking driver, and `DB_WARM_CONNECTIONS`
defaults to `DB_MAX_CONNECTIONS`, so every process opens its whole pool
while it boots, before it accepts a request. Opening a MySQL connection
has no non-blocking form; opened later, it would stall every request in
the process for the handshake, and could get a descriptor numbered 1024
or above, which `mysqli_poll()` (built on `select()`) cannot watch. A
MySQL connection discarded after a failure is reopened inside the
request that finds the pool short, with that same stall and descriptor
ceiling. PostgreSQL connects without blocking and has neither.

Each process has its own pool, so the server holds
`APP_CORES × DB_MAX_CONNECTIONS` connections from boot on. Keep that
below the database's `max_connections`, with room for migrations,
consoles and other deployments.

The default connection and every connection an entity names open while
the process boots. Another `DB_<NAME>_*` connection the application
queries through `db.<name>` opens on its first `get()`, inside whichever
request asks first, so its warm-up would stall the process then. Bind it
in `bootstrap.php` with `eager: true`, as
{ref}`database-reference-registration` shows for `db.default`, so it
opens at boot too.

A request waits for a pooled connection without a deadline while all of
them are leased. `APP_MAX_CONNECTIONS` is what bounds how many requests
can wait. A request that holds a transaction and then waits for a pooled
connection from its own `concurrently()` task can wait forever when the
pool is smaller than the work: size `DB_MAX_CONNECTIONS` above the
connections one request uses at once.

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

Each server process reports to the supervisor once it serves, after its
application has booted and its pool is open. A process that dies while
the supervisor runs is replaced: at once when it had served for five
seconds or more, otherwise after a delay that doubles up to ten seconds.
A process that exits before it reports is a boot failure, a database
that refuses connections during warm-up for example. When one slot fails
to boot five times in a row, the supervisor stops the other processes and
exits with status `1`, so the container stops instead of staying up
without a server. Every exit and restart is written to the error log.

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
- {doc}`event-loop-extension`: running the loop in C instead of
  revolt/event-loop.
- {doc}`performance-tuning`: sizing the database pool.
