# Native HTTP Server

`kinetis/http-server` serves a Kinetis application from an HTTP/1.1
server written for Kinetis on the Revolt event loop, without amphp. It
is an alternative to {doc}`amphp-runtime`, which stays the recommended
runtime: both fork one process per core under the same supervisor, read
the same settings, warm the same database pool and drain the same way,
and each process serves many requests at once, each on its own Fiber.
The native server does less work per request: a request on a
kept-alive connection costs one read and one write on its socket.

The server is opt-in: its entrypoint selects it, and runtime detection
never does. Application code does not change.

## Install and run

```{code-block} bash
composer require kinetis/http-server
vendor/bin/kinetis-serve
```

`vendor/bin/kinetis-serve` replaces `public/index.php`, the way
`vendor/bin/kinetis-amphp` does. Its PHP extensions, PHP settings,
`APP_*` variables, readiness at `GET /__kinetis/health`, database budget
and signal handling are the amphp runtime's; read
{doc}`amphp-runtime` for them. Install one of the two runtime packages,
not both.

## What differs from the amphp runtime

- The request body is read whole, up to `MAX_BODY_SIZE`, before the
  application runs, and handed to it as a buffered stream. A request
  that declares a larger body is answered `413` with the message
  `RequestBodyMiddleware` gives, and the connection closes, before any
  of the body is read. A chunked body is refused at the chunk that
  passes the ceiling.
- Requests whose framing two parsers could read differently are
  refused with `400` and the connection closes: `Content-Length` with
  `Transfer-Encoding`, `Content-Length` values that differ, a coding
  other than exactly `chunked`, a folded or malformed header line, a
  line ended by a bare LF, a missing or repeated `Host` on HTTP/1.1,
  and a trailer section. A request line past 8 KiB is `414`; a header
  section past 32 KiB or 100 fields is `431`.
- A request's header section must arrive within 10 seconds of its first
  byte, its body may not go 30 seconds without a byte, and a kept-alive
  connection closes after `APP_KEEPALIVE_TIMEOUT` idle seconds, 75 by
  default. Keep it above the idle timeout of the load balancer in
  front, so the load balancer closes an idle connection first and never
  sends a request into one the server is closing. A response, streamed or
  buffered, has no deadline, so an event stream may stay silent past
  any heartbeat interval. A client that stops reading is cut off
  instead: once a response's unsent bytes wait `APP_WRITE_TIMEOUT`
  seconds, 30 by default, without the client taking any, the connection
  closes as if the client had left.
- Pipelined requests are answered in order, one at a time per
  connection. A client that leaves is seen while its request runs, so
  `ClientConnectionInterface::isGone()` turns true before the response
  is written.

TLS, HTTP/2 and h2c, WebSocket, request trailers, streamed request
bodies and `sendfile` are not supported; put a proxy in front for TLS
or HTTP/2.
