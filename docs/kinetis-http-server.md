# Kinetis HTTP Server

`kinetis/http-server` is the recommended way to run a Kinetis
application, and the first runtime adapter to consider. It is an
HTTP/1.1 server written for Kinetis on the Revolt event loop: one PHP
process serves many requests at once, each on its own Fiber, with no
web server between the client and PHP, and a supervisor
(`kinetis/process-supervisor`) forks one such process per core. A
request on a kept-alive connection costs one read and one write on its
socket.

Terminate TLS and HTTP/2 at the proxy. The AMPHP runtime
({doc}`amphp-runtime`) runs the same process model on AMPHP's HTTP/1.1
server under the same supervisor. The other runtimes, and how one is
chosen, are in {doc}`runtime-adapters`.

The server is opt-in: its entrypoint selects it, and runtime detection
never does. Application code does not change.

## Install and run

```{code-block} bash
composer require kinetis/http-server
vendor/bin/kinetis-serve
```

`vendor/bin/kinetis-serve` replaces `public/index.php`. It finds the
project root from Composer's bin directory, reads `.env` and the
environment, binds the listening socket, and forks the server processes.
Each process boots the application through `HttpStartup`, the same boot
`public/index.php` runs, and then serves. Install one server runtime
package, this one or `kinetis/amphp-adapter`, not both.

It runs on PHP `>=8.5 <8.7`, on Linux or macOS, and needs:

- `ext-pcntl`, `ext-posix` and `ext-sockets`, for the supervisor;
- on PHP 8.5, `ext-event`, required once a process can hold about 1000
  file descriptors, which the default settings allow: every client
  connection is a descriptor the process's loop watches,
  `APP_MAX_CONNECTIONS` defaults to 1000, and the database pool and
  other clients add their own. PHP 8.6 needs no extension for this (see
  {doc}`runtime-adapters`'s "Install `ext-event`"), and neither does
  the native event loop extension on either version (see
  {doc}`event-loop-extension`);
- `ext-eio`, only to serve static files ("Static files" below).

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
image ("The image" below) sets all of the above.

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
example image installs). Without that, only the classes
of `classmap` autoload rules load. Size `opcache.memory_consumption`,
`opcache.interned_strings_buffer` and `opcache.max_accelerated_files`
for the whole classmap, and install production dependencies with
`--no-dev`.

A compile-time fatal error in any classmap class, such as a vendor
class the application never uses whose method signature is
incompatible with its parent, cannot be caught and fails the boot. Set
`APP_OPCACHE_WARMUP=false` to load classes on first use again.

(kinetis-http-server-image)=

### The image

The package ships an example image,
`vendor/kinetis/http-server/Dockerfile`
([source](https://github.com/kinetis-dev/kinetis/blob/main/packages/http-server/Dockerfile)).
On pinned PHP and Composer images, it installs the extensions above for
both MySQL and PostgreSQL (`ext-intl` for `kinetis/i18n` as well, and
`ext-eio` with PIE for static files), the PHP settings above and the
application's dependencies, runs
`kinetis build`, and starts `vendor/bin/kinetis-serve` with a health
check on `/__kinetis/health`. Its comments name the extensions and
system packages to drop for a database or `kinetis/i18n` the
application does not use. Copy it to the application's root and build
there:

```{code-block} bash
cp vendor/kinetis/http-server/Dockerfile .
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
| `APP_SHUTDOWN_TIMEOUT` | `20` | Seconds a process lets in-flight requests run after `SIGTERM` or `SIGINT` |
| `APP_KEEPALIVE_TIMEOUT` | `75` | Seconds an idle kept-alive connection stays open |
| `APP_WRITE_TIMEOUT` | `30` | Seconds a response's unsent bytes may wait without the client taking any before the connection is closed |
| `APP_OPCACHE_WARMUP` | `true` | Load the classmap's classes into opcache before the fork |
| `MAX_BODY_SIZE` | `2097152` | Bytes of request body, read whole before the application runs |
| `APP_STATIC_ROOT` | *(empty)* | Directory whose files the server answers itself; empty serves none ("Static files" below) |
| `APP_STATIC_CACHE_CONTROL` | *(empty)* | `Cache-Control` per path prefix, as `prefix=value` rules separated by `;` |

The supervisor validates every value before it forks: a port outside
`0`–`65535`, fewer than one process or connection, or a timeout that is
not a positive number of seconds stops it at start. A static file
setting the server refuses stops `vendor/bin/kinetis-serve` before the
supervisor starts, with one line on standard error and exit status `1`.

`APP_CORES=1` still forks one server process, so a crashed process is
restarted the same way as with several. Set `APP_CORES` to the CPUs the
container may use.

Keep `APP_KEEPALIVE_TIMEOUT` above the idle timeout of the load
balancer in front, so the load balancer closes an idle connection first
and never sends a request into one the server is closing.

(kinetis-http-server-static-files)=

## Static files

With `APP_STATIC_ROOT` set, the server answers a `GET` or `HEAD` for a
file under that directory itself, so built scripts, stylesheets, images,
fonts and WebAssembly need nothing in front of the server. Such a
request never reaches the application: no route or middleware runs for
it, the global security headers included. Every other request reaches
the application as before.

```{code-block} ini
APP_STATIC_ROOT=public
APP_STATIC_CACHE_CONTROL=/assets/=public,max-age=31536000,immutable;/ext/=no-cache
```

A relative root is resolved against the project root. Before it forks,
the server checks that the root is a readable directory and that each
`APP_STATIC_CACHE_CONTROL` rule is well formed: a prefix that starts
with `/`, a non-empty value, no prefix twice and no control character.
A file's response takes the value of the longest prefix its path starts
with; a path no prefix matches gets no `Cache-Control`.

A request is answered from a file only when nothing about it is
doubtful. Anything else goes to the application:

- the method is `GET` or `HEAD`;
- its path, percent-decoded once, holds no NUL byte, no backslash, no
  empty segment (`//` or a trailing `/`) and no segment starting with a
  dot, so `..`, dotfiles and `.well-known` stay the application's;
- its last segment ends in one of a fixed list of web asset extensions,
  which also gives the `Content-Type`; `.php` is not one of them;
- the file exists and is a regular file. A symlink inside the root is
  followed, wherever it points.

The response carries `Content-Length`, `Last-Modified`, a weak `ETag`
built from the size and modification time, `X-Content-Type-Options:
nosniff` and `Accept-Ranges: bytes`. `If-None-Match` and
`If-Modified-Since` give `304`, and one byte range gives `206`; a
request for several ranges gets the whole file. There are no directory
indexes, no compression and no precompressed variants.
{doc}`appendix-packages`, under `kinetis/http-server`, lists the
extensions and the exact conditional and range rules.

The server reads each file 64 KiB at a time through `ext-eio`, so a read
never blocks the event loop, and each piece waits for the client as a
streamed body does, under `APP_WRITE_TIMEOUT`. With `APP_STATIC_ROOT`
set, the server refuses to start without `ext-eio`; there is no
fallback. Install it with PIE, on PHP 8.5 and 8.6 alike:

```{code-block} bash
pie install osmanov/pecl-eio:^4.0.2
```

It builds from source, which on Alpine needs `$PHPIZE_DEPS`,
`linux-headers` and `unzip`; the example image installs it. A file
replaced or rewritten while it is being sent ends that response's
connection after the bytes already sent, and the next request gets the
new file.

## Database connections

The entrypoint selects the native non-blocking database driver, and
every process opens its whole pool while it boots, before it accepts a
request ({doc}`persistence`'s "Driver selection"). Each process has its
own pool, so the server holds `APP_CORES × DB_MAX_CONNECTIONS`
connections from boot on: keep that below the database's
`max_connections` ({doc}`persistence`'s "Sizing `maxConnections` under
worker mode").

## HTTP behaviour

- Keep-alive, and pipelined requests answered in order, one at a time
  per connection. HTTP/1.0 connections close after each response.
- Sized and chunked request bodies and `Expect: 100-continue`. The body
  is read whole, up to `MAX_BODY_SIZE`, before the application runs,
  and handed to it as a buffered stream. A request that declares a
  larger body is answered `413` with the message
  `RequestBodyMiddleware` gives, and the connection closes, before any
  of the body is read. A chunked body is refused at the chunk that
  passes the ceiling.
- Any method token; origin-form, absolute-form (whose authority wins
  over `Host`), `*` and `CONNECT` authority targets. A `HEAD` request
  gets the route's headers and no body (see "What runs differently"
  below).
- Requests whose framing two parsers could read differently are refused
  with `400` and the connection closes: `Content-Length` with
  `Transfer-Encoding`, `Content-Length` values that differ, a coding
  other than exactly `chunked`, a folded or malformed header line, a
  line ended by a bare LF, a missing or repeated `Host` on HTTP/1.1,
  and a trailer section. A request line past 8 KiB is `414`; a header
  section past 32 KiB or 100 fields is `431`.
- A request's header section must arrive within 10 seconds of its
  first byte, and its body may not go 30 seconds without a byte. A
  kept-alive connection closes after `APP_KEEPALIVE_TIMEOUT` idle
  seconds.
- A response, streamed or buffered, has no deadline, so an event stream
  may stay silent past any heartbeat interval. A client that stops
  reading is cut off instead: once a response's unsent bytes wait
  `APP_WRITE_TIMEOUT` seconds without the client taking any, the
  connection closes as if the client had left. A client that keeps
  reading is never cut off.
- A `StreamedResponse` is chunked on a kept-alive connection and ended
  by closing the connection otherwise. Up to 64 KiB of a body wait
  between the emitter and the connection; past that, a write waits
  until the client has taken more.
- A client that leaves is seen while its request runs, so
  `ClientConnectionInterface::isGone()` turns true before the response
  is written, and a streamed emitter's next write throws
  `ClientGoneException`.

TLS, HTTP/2 and h2c, WebSocket, request trailers, streamed request
bodies and `sendfile` are not supported; static files are read through
`ext-eio` and written like any other response. The server speaks plain
HTTP/1.1: `REMOTE_ADDR` is the socket peer, the proxy's address behind
one, and the scheme is `http` unless that peer is listed in
`TRUSTED_PROXIES` and sends `X-Forwarded-Proto` (see
{doc}`runtime-adapters`'s "Forwarded headers: trust only your edge").

(what-runs-differently)=

## What runs differently

Requests overlap in one process, under this server and the AMPHP
runtime alike. Code that is correct under FrankenPHP because one
request runs at a time per thread can break here:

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
  what yields. The server's own static file reads go through `ext-eio`
  and never block.
- **Fatal errors.** An exception that escapes the handler is answered
  `500` for its own request. A fatal error, such as exhausting
  `memory_limit`, `exit()` or a stack overflow, ends the process and
  every request in flight on it, up to `APP_MAX_CONNECTIONS`. The
  supervisor restarts the process ({ref}`supervisor-restarts`). Under
  FrankenPHP the same fault costs one request.
- **Garbage collection.** Kinetis does not run a full cycle collection
  after each request, which would pause every request in flight; PHP's
  own collector runs when its buffer fills.
- **`HEAD`.** As under every runtime, a `HEAD` request runs the `GET`
  route for its path unless a `#[Head]` route matches it, and the Kernel
  drops the body; see [HEAD and
  QUERY](routing-validation.md#head-and-query). A `Content-Length` the
  route declares on a buffered response is sent as declared, so a route
  can answer with the `GET` length over an empty body; without one, the
  length of the body it returned is sent. A streamed response gets its
  head and no body, and its emitter never runs. A `HEAD` for a static
  file is answered without a route, with the `GET` headers and no body.

Telemetry is per request: OpenTelemetry context is Fiber-bound, and a
request span starts from the request's own trace headers, never from
whatever an earlier request left on a reused Fiber.

## Readiness and health

`GET /__kinetis/health` answers `204` without reaching the application.
A process starts serving only after its application has booted and its
pool is open, so an answer means the process that was handed the
connection is ready. The supervisor binds the socket before any process
boots, so a TCP connect succeeds before anything is ready: probe the
health route, not the port.

`GET /__kinetis/ready` is the readiness probe: it runs the
application's dependency checks and answers `503` while one fails. See
{ref}`runtime-adapters-readiness` for its contract and a Kubernetes
example.

## Graceful shutdown

`SIGTERM` or `SIGINT` to the supervisor stops the server:

1. The supervisor closes its listening socket and sends `SIGTERM` to
   every server process. From then on the kernel refuses a new
   connection instead of queueing it.
2. Each process stops taking connections, closes its idle ones, and
   lets in-flight requests run for up to `APP_SHUTDOWN_TIMEOUT`
   seconds. A request still running then is cut without a response.
   The process then disposes the application and its pools, and exits.
3. The supervisor waits for the processes and kills one still running
   five seconds after the timeout. It exits with status `0` when every
   process exited on its own, and `1` when it had to kill one.

A server process signalled directly drains the same way, and another
`SIGTERM` or `SIGINT` while it drains does not cut the drain short.

A server process also drains and exits when its supervisor goes away
without stopping it, killed or ended by a signal it does not handle:
it finds its channel to the supervisor closed and stops as if it had
been sent `SIGTERM`. A process notices while it waits for a
connection, which it does whenever it holds fewer than
`APP_MAX_CONNECTIONS`.

(supervisor-restarts)=

### Restarts

Each server process reports to the supervisor once it serves, after its
application has booted and its pool is open. A process that dies while
the supervisor runs is replaced: at once when it had served for five
seconds or more, otherwise after a delay that doubles up to ten seconds.
A process that exits before it reports is a boot failure, a database
that refuses connections during warm-up for example. When one slot fails
to boot five times in a row, the supervisor stops the other processes and
exits with status `1`, so the container stops instead of staying up
without a server. Every exit and restart is written to the error log.

## See also

- {doc}`runtime-adapters`: the other runtimes and the settings every
  runtime shares.
- {doc}`amphp-runtime`: the same process model and supervisor on
  AMPHP's HTTP server.
- {doc}`performance-tuning`: sizing processes and the database pool.
- {doc}`concurrency`: what overlaps inside one request.
- {doc}`event-loop-extension`: running the loop in C instead of
  revolt/event-loop.
