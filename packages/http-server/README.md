<p align="center">
  <img src="logo.svg" alt="Kinetis" width="420">
</p>

<p align="center">
  <strong>kinetis/http-server</strong>
  <br>
  <strong>Native HTTP/1.1 server for Kinetis</strong>
</p>

<p align="center">
  <a href="https://packagist.org/packages/kinetis/http-server"><img src="https://img.shields.io/packagist/v/kinetis/http-server?label=version" alt="Packagist Version"></a>
  <a href="https://packagist.org/packages/kinetis/http-server"><img src="https://img.shields.io/packagist/dt/kinetis/http-server" alt="Packagist Downloads"></a>
  <a href="https://packagist.org/packages/kinetis/http-server"><img src="https://img.shields.io/packagist/php-v/kinetis/http-server" alt="PHP Version"></a>
  <a href="https://packagist.org/packages/kinetis/http-server"><img src="https://img.shields.io/packagist/l/kinetis/http-server" alt="License"></a>
  <a href="https://github.com/kinetis-dev/kinetis/actions/workflows/ci.yml"><img src="https://github.com/kinetis-dev/kinetis/actions/workflows/ci.yml/badge.svg" alt="CI"></a>
</p>

---

Part of [Kinetis](https://kinetis.dev/), a non-blocking PHP framework for
API-first applications, developed in the
[kinetis-dev/kinetis](https://github.com/kinetis-dev/kinetis) monorepo.

A native HTTP/1.1 server for a Kinetis application, built directly on
the Revolt event loop with no amphp dependency. One PHP process serves
many requests at once, each on its own Fiber, with no web server in
front. [`kinetis/process-supervisor`](https://github.com/kinetis-dev/process-supervisor)
forks one process per core, hands each new connection to the process
holding the fewest, restarts one that dies, and drains them on
`SIGTERM` or `SIGINT`. It is an alternative to
[`kinetis/amphp-adapter`](https://github.com/kinetis-dev/amphp-adapter),
the documented default runtime, with less work per request.

```sh
composer require kinetis/http-server
vendor/bin/kinetis-serve
```

The entrypoint replaces `public/index.php`; the application itself does
not change. It runs on PHP `>=8.5 <8.7` and needs `ext-pcntl`,
`ext-posix` and `ext-sockets`, and, on PHP 8.5, `ext-event` once a
process can hold about 1000 file descriptors. It selects the native
database drivers and warms each pool to `DB_MAX_CONNECTIONS` before the
process accepts a request.

It reads the settings the amphp runtime reads, `APP_KEEPALIVE_TIMEOUT` and
`APP_WRITE_TIMEOUT`:

| Variable | Default | Meaning |
|---|---|---|
| `APP_HOST` | `0.0.0.0` | Address to listen on |
| `APP_PORT` | `8080` | Port to listen on |
| `APP_CORES` | `1` | Server processes |
| `APP_MAX_CONNECTIONS` | `1000` | Client connections per process |
| `APP_SHUTDOWN_TIMEOUT` | `20` | Seconds to drain in-flight requests on `SIGTERM` or `SIGINT` |
| `APP_KEEPALIVE_TIMEOUT` | `75` | Seconds an idle kept-alive connection stays open; keep it above the load balancer's idle timeout |
| `APP_WRITE_TIMEOUT` | `30` | Seconds a response's unsent bytes may wait without the client taking any before the connection closes |
| `APP_OPCACHE_WARMUP` | `true` | Load the classmap's classes into opcache before forking |
| `MAX_BODY_SIZE` | `2097152` | Bytes of request body, read whole before the application runs |

## HTTP/1.1 scope

- Keep-alive, pipelined requests answered in order, sized and chunked
  request bodies, `Expect: 100-continue`, `HEAD` with the declared
  `Content-Length` and no body. HTTP/1.0 connections close after each
  response.
- Any method token; origin-form, absolute-form (whose authority wins
  over `Host`), `*` and `CONNECT` authority targets.
- Streamed responses are chunked on a kept-alive connection and end
  with the connection otherwise. A write past 64 KiB of unsent bytes
  waits for the client.
- `GET /__kinetis/health` answers `204` without the application once a
  process has booted.
- Not supported: TLS, HTTP/2 and h2c, WebSocket, trailers, streaming
  request bodies and `sendfile`.

## Limits and timeouts

| Limit | Answer |
|---|---|
| Request line over 8 KiB | `414` |
| Header section over 32 KiB or 100 fields | `431` |
| Body over `MAX_BODY_SIZE` | `413`, before a declared body is read |
| Ambiguous framing: `Content-Length` with `Transfer-Encoding`, differing lengths, a coding other than `chunked`, a folded or malformed header line, a bare LF, a missing or repeated `Host` on HTTP/1.1, a trailer | `400` |

Each of these answers closes the connection. A request's header section
must arrive within 10 seconds of its first byte, a body may not go 30
seconds without a byte, and a kept-alive connection closes after
`APP_KEEPALIVE_TIMEOUT` idle seconds. A response has no deadline, but a
client that stops reading one is closed once its unsent bytes have
waited `APP_WRITE_TIMEOUT` seconds.

The [native HTTP server guide](https://kinetis.dev/docs/native-http-server.html)
covers running it beside the [amphp runtime guide](https://kinetis.dev/docs/amphp-runtime.html),
which describes the supervision, database budget and draining both
share.
