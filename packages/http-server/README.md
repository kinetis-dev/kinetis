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

The Kinetis HTTP server, the recommended way to run a Kinetis
application: an HTTP/1.1 server built directly on the Revolt event
loop. One PHP process serves many requests at once, each on its own
Fiber, with no web server in front.
[`kinetis/process-supervisor`](https://github.com/kinetis-dev/process-supervisor)
forks one process per core, hands each new connection to the process
holding the fewest, restarts one that dies, and drains them on
`SIGTERM` or `SIGINT`. Terminate TLS and HTTP/2 at the proxy.
[`kinetis/amphp-adapter`](https://github.com/kinetis-dev/amphp-adapter)
runs the same process model on AMPHP's HTTP server.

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

With `APP_STATIC_ROOT` set, it answers `GET` and `HEAD` for files under
that directory itself, before the application, with `Cache-Control` per
path prefix from `APP_STATIC_CACHE_CONTROL`, conditional requests and
single byte ranges. It reads them through `ext-eio`, which it then
requires: `pie install osmanov/pecl-eio:^4.0.2`.

This package's `Dockerfile` is an example image for an application. It
installs the extensions for both databases, `ext-intl` for
`kinetis/i18n` and `ext-eio` for static files; an application drops the
ones it does not use.

The [Kinetis HTTP server guide](https://kinetis.dev/docs/kinetis-http-server.html)
is the reference for its `APP_*` settings and their defaults, the
HTTP/1.1 it speaks, static files, the limits and timeouts it applies,
readiness, and graceful shutdown.
