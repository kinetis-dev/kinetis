# Native Event Loop

Two packages move a Kinetis application's event loop from PHP into C:

- **`kinetis/ext-eventloop`**, the PHP extension `kinetis_eventloop`
  ([source](https://github.com/kinetis-dev/ext-eventloop)). It
  implements the event loop of
  [revolt/event-loop](https://github.com/revoltphp/event-loop) 1.1.0 in
  C, with the same classes, methods and semantics under the `Kinetis\`
  namespace: `Kinetis\EventLoop` in place of `Revolt\EventLoop`,
  `Kinetis\EventLoop\Driver` in place of `Revolt\EventLoop\Driver`, and
  so on. The loop, its callback Fibers and the I/O multiplexing run in
  the extension.
- **`kinetis/eventloop-revolt-bridge`**
  ([source](https://github.com/kinetis-dev/eventloop-revolt-bridge)),
  a Composer package that makes the extension's classes available under
  the `Revolt\` names and replaces revolt/event-loop. Kinetis, AMPHP v3
  and every other library written against Revolt then run on the
  extension unchanged.

The extension is the loop; the bridge is what lets code that names
Revolt use it. Neither depends on Kinetis, and an application needs
both: the bridge requires the extension, and Kinetis and its satellites
name only `Revolt\` classes.

## What it changes

**Throughput.** The extension's own comparison
([Performance](https://github.com/kinetis-dev/ext-eventloop/blob/main/docs/technical.md#performance))
ran two builds of one Kinetis application on the AMPHP runtime that
differed only in the loop: userland revolt/event-loop with `ext-event`'s
driver against the extension with the bridge. On PHP 8.6, over
TechEmpower-style json, plaintext, db, fortunes, queries and updates
tests on MySQL, at concurrency 16 to 256 and in 4 rounds, the extension
served about 14% more requests per second, and was faster at every
measured point, by 1.05× to 1.31×. The
gain was largest with database I/O: +16-22% on db, fortunes and
updates, +10-15% on queries, and +6-8% on json and plaintext. p99
latency was 10% lower (a median of 8.7 ms against 10.6 ms), CPU use was
about equal and memory use 1.3% lower. The figures come from one arm64
machine running containers, so the ratio between the builds is the
result, not the absolute throughput. That page holds the setup, the
method and the per-round results.

**No descriptor ceiling without another extension.** Revolt's own
driver on PHP 8.5 is built on `select()`, which cannot watch a file
descriptor numbered 1024 or above, so a PHP 8.5 worker needs `ext-event`
(see {doc}`runtime-adapters`'s "Install `ext-event`"). The extension's
default driver watches streams with epoll on Linux and kqueue on macOS,
which have no such ceiling, on every supported PHP version. With the
extension, `ext-event`, `ext-ev` and `ext-uv` are not needed and not
used.

**Fewer Fibers created.** When a callback suspends its Fiber, for
example AMPHP's `async()` awaiting, the extension keeps that Fiber for
the next callback instead of creating a new one, whenever nothing can
observe it. PHP code cannot tell a reused Fiber from a new one.

## Install the extension

`kinetis_eventloop` needs PHP 8.4 or later, NTS or ZTS, and a POSIX
system; it is tested on PHP 8.4, 8.5 and 8.6, on Linux (epoll) and macOS
(kqueue). Kinetis itself runs on PHP `>=8.5 <8.7`.

### With PIE

[PIE](https://github.com/php/pie) 1.4.0 or newer installs the latest
release and enables it:

```{code-block} bash
pie install kinetis/ext-eventloop
```

Releases carry pre-built binaries for PHP 8.4, 8.5 and 8.6, NTS and
ZTS, on Linux x86_64 and arm64 (glibc 2.34 or newer, and musl) and on
macOS arm64. PIE downloads the matching binary and needs no compiler;
elsewhere it builds from source. PIE unpacks the binary with PHP's zip
extension or the `unzip` command, so an image without either, such as
the Debian-based official PHP images, needs `apt-get install unzip`
first.

### From source

```{code-block} bash
git clone --branch v1.0.0 https://github.com/kinetis-dev/ext-eventloop.git
cd ext-eventloop
phpize
./configure --enable-kinetis_eventloop
make
sudo make install
```

Then enable it in `php.ini` or a `conf.d` file:

```{code-block} ini
extension=kinetis_eventloop
```

The extension has no ini settings of its own.

### In a Docker image

For the example image of the Kinetis HTTP server or the AMPHP runtime
(see {ref}`kinetis-http-server-image`), remove `ext-event`: the `pecl install … event` and
`docker-php-ext-enable event` commands and the `libevent` and
`libevent-dev` packages. Install the extension in their place, before
`composer install`, which checks the bridge's `ext-kinetis_eventloop`
requirement:

```{code-block} dockerfile
RUN --mount=type=bind,from=ghcr.io/php/pie:bin,source=/pie,target=/usr/local/bin/pie \
    apk add --no-cache --virtual .pie-deps unzip \
 && pie install --no-cache kinetis/ext-eventloop \
 && apk del .pie-deps
```

The mount makes PIE available during this step only, from PIE's own
image. On a Debian-based image, install and remove `unzip` with
`apt-get` instead.

## Require the bridge

```{code-block} bash
composer require kinetis/eventloop-revolt-bridge
```

The bridge declares `replace: revolt/event-loop ~1.1.0`. Composer
removes an installed revolt/event-loop and resolves every package whose
requirement accepts 1.1.x, such as AMPHP's `^1` and
`kinetis/amphp-adapter`'s `^1.1.0`, to the bridge instead. A requirement that excludes 1.1.x
cannot be installed beside it.

When `vendor/autoload.php` loads, the bridge aliases every `Revolt\`
class, interface and enum to its `Kinetis\` counterpart with
`class_alias()`. An alias is the same class, so `instanceof`, `catch`,
type declarations, final classes and enum cases all see one class.

Nothing else is configured. A Kinetis application picks the loop up
through Composer alone: the Kinetis HTTP server, the AMPHP runtime,
`concurrently()`, the native
database drivers, the Redis and HTTP clients and every other package
that calls `Revolt\EventLoop` run on the extension. The AMPHP runtime's
supervisor forks its server processes before any loop exists, as it
does with Revolt, and each process then starts its own.

## Check it is active

The extension reports its version and the backend it selects, here on
Linux:

```{code-block} bash
php --ri kinetis_eventloop
```

```{code-block} text
Kinetis event loop support => enabled
Extension version => 1.0.0
revolt/event-loop API version => 1.1.0
Native backends, in order of preference => epoll, poll, select
Native backend => epoll
```

From the project root, the `Revolt\` facade names the extension's
driver:

```{code-block} bash
php -r 'require "vendor/autoload.php"; $d = Revolt\EventLoop::getDriver(); echo get_class($d), " ", $d->getBackend(), "\n";'
```

```{code-block} text
Kinetis\EventLoop\Driver\NativeDriver epoll
```

Without the extension, `composer install` fails its platform check on
`ext-kinetis_eventloop`.

## Drivers and backends

`Revolt\EventLoop::getDriver()` returns the extension's `NativeDriver`
by default. It watches streams with the best backend available, in the
order epoll, kqueue, poll, select. The `select` backend has the
`select()` ceiling: it refuses a descriptor numbered 1024 or above.

`StreamSelectDriver`, `TracingDriver` and userland drivers passed to
`EventLoop::setDriver()` work as in Revolt. `EvDriver`, `EventDriver`,
`UvDriver` and `IoPollDriver` exist, but `isSupported()` returns
`false` and constructing one throws, also when ext-ev, ext-event or
ext-uv is loaded. On PHP 8.6, the default driver stands in for Revolt's
`Io\Poll` driver.

The extension reads its own environment variables, not Revolt's
`REVOLT_DRIVER` and `REVOLT_DRIVER_DEBUG_TRACE`:

| Variable | Effect |
|---|---|
| `KINETIS_EVENTLOOP_DRIVER` | Name of a `Driver` class to create instead of `NativeDriver` |
| `KINETIS_EVENTLOOP_DRIVER_DEBUG_TRACE` | Wraps the driver in `TracingDriver` when set to a true value |
| `KINETIS_EVENTLOOP_NATIVE_BACKEND` | Forces `NativeDriver`'s backend: `epoll`, `kqueue`, `poll` or `select` |

## Differences from Revolt

The public API is revolt/event-loop 1.1.0's. Revolt's own test suite,
and the suites of amphp/amp and amphp/byte-stream, run against the
extension. For file I/O, amphp/file with `ext-eio` (installed with
`pie install osmanov/pecl-eio:^4.0.2`) is verified under the extension: its
default driver is then the eio one, whose reads leave the loop running,
and the Kinetis HTTP server serves static files through it. amphp/file's
uv driver is unavailable under the extension. The differences that code
can observe:

- **Class names in messages and traces.** Error messages, callback
  descriptions and stack traces name the `Kinetis\` classes, also when
  the code uses the `Revolt\` names. Stack traces of callbacks and
  resumed Fibers lack Revolt's `Fiber->start()`, `Fiber->resume()` and
  loop-Fiber frames.
- **Revolt's internal classes.** `Revolt\EventLoop\Internal\AbstractDriver`
  exists but cannot be extended, and its protected hooks do not exist.
  `DriverCallback`, `TimerQueue` and `ClosureHelper` are not defined.
  Revolt marks all of them `@internal`.
- **Buffered stream data.** `NativeDriver` polls file descriptors, as
  Revolt's ev, event and uv drivers do: data already buffered inside a
  PHP stream does not make it readable. AMPHP disables stream read
  buffers; `StreamSelectDriver` keeps `stream_select()`'s behavior.
- **`NAN` delays and intervals** are rejected with Revolt's "must be
  greater than or equal to zero" error. Revolt accepts them.
- **No loop Fiber.** The loop runs on `{main}`'s stack. Callbacks and
  microtasks still run in callback Fibers; only destructors the loop
  itself triggers, outside a callback, run on `{main}`, where
  `Fiber::getCurrent()` is `null`.
- **Signals** are handled process-wide. When several drivers watch one
  signal, the first to dispatch consumes it.
- **Fiber reuse** is visible to extensions that watch Fibers, such as
  debuggers and profilers: they see far fewer Fibers created. Each
  driver keeps up to 64 parked Fibers until it is freed.

[Differences from revolt/event-loop](https://github.com/kinetis-dev/ext-eventloop/blob/main/docs/technical.md#differences-from-revoltevent-loop)
is the complete list.

The extension replaces the event loop only. mysqli's own poll, which the
native MySQL driver waits on, keeps its separate descriptor ceiling (see
{doc}`performance-tuning`'s "mysqli's poll limit").

## See also

- {doc}`kinetis-http-server` and {doc}`amphp-runtime`: the runtimes whose
  loop carries every client connection.
- {doc}`runtime-adapters`: the loop driver each runtime gets without the
  extension.
- {doc}`concurrency`: what runs on the loop inside one request.
