<p align="center">
  <img src="logo.svg" alt="Kinetis" width="420">
</p>

<p align="center">
  <strong>kinetis/amphp-adapter</strong>
  <br>
  <strong>amphp HTTP server runtime for Kinetis</strong>
</p>

<p align="center">
  <a href="https://packagist.org/packages/kinetis/amphp-adapter"><img src="https://img.shields.io/packagist/v/kinetis/amphp-adapter?label=version" alt="Packagist Version"></a>
  <a href="https://packagist.org/packages/kinetis/amphp-adapter"><img src="https://img.shields.io/packagist/dt/kinetis/amphp-adapter" alt="Packagist Downloads"></a>
  <a href="https://packagist.org/packages/kinetis/amphp-adapter"><img src="https://img.shields.io/packagist/php-v/kinetis/amphp-adapter" alt="PHP Version"></a>
  <a href="https://packagist.org/packages/kinetis/amphp-adapter"><img src="https://img.shields.io/packagist/l/kinetis/amphp-adapter" alt="License"></a>
  <a href="https://github.com/kinetis-dev/kinetis/actions/workflows/ci.yml"><img src="https://github.com/kinetis-dev/kinetis/actions/workflows/ci.yml/badge.svg" alt="CI"></a>
</p>

---

Part of [Kinetis](https://kinetis.dev/), a non-blocking PHP framework for
API-first applications, developed in the
[kinetis-dev/kinetis](https://github.com/kinetis-dev/kinetis) monorepo.

Serves a Kinetis application from amphp's HTTP/1.1 server on the Revolt
event loop: one PHP process serves many requests at once, each on its
own Fiber, with no web server in front. A supervisor forks one process
per core, hands each new connection to the process holding the fewest,
restarts one that dies, and drains them on `SIGTERM` or `SIGINT`.

```sh
composer require kinetis/amphp-adapter
vendor/bin/kinetis-amphp
```

The entrypoint replaces `public/index.php`; the application itself does
not change. It runs on PHP `>=8.5 <8.7` and needs `ext-pcntl`,
`ext-posix` and `ext-sockets`, and, on PHP 8.5, `ext-event` once a
process can hold about 1000 file descriptors
([descriptor ceiling](https://kinetis.dev/docs/runtime-adapters.html#the-event-loop-and-the-descriptor-ceiling)).
The runtime selects the native database
drivers and warms each pool to `DB_MAX_CONNECTIONS`:

| Extension | Serves |
|---|---|
| `ext-mysqli` | MySQL, the native driver |
| `ext-pgsql` | PostgreSQL, the native driver |
| `ext-pdo_mysql` | MySQL, for the `migrate*` commands, which always use PDO, and `DB_DRIVER=pdo` |
| `ext-pdo_pgsql` | PostgreSQL, the same |

This package's `Dockerfile` is an example image for an application. It
installs the extensions for both databases, and `ext-intl` for
`kinetis/i18n`; an application drops the ones it does not use.

| Variable | Default | Meaning |
|---|---|---|
| `APP_HOST` | `0.0.0.0` | Address to listen on |
| `APP_PORT` | `8080` | Port to listen on |
| `APP_CORES` | `1` | Server processes |
| `APP_MAX_CONNECTIONS` | `1000` | Client connections per process |
| `APP_SHUTDOWN_TIMEOUT` | `20` | Seconds to drain in-flight requests on `SIGTERM` or `SIGINT` |
| `APP_OPCACHE_WARMUP` | `true` | Load the classmap's classes into opcache before forking |

`GET /__kinetis/health` answers `204` once a process has booted.
A streamed response is sent as its emitter writes it, over HTTP/1.1;
amphp closes a streamed body that stays silent for 30 seconds.

Loading classes before forking is skipped when opcache is not running,
and covers every class only with an optimized classmap (`composer dump-autoload -o` or
`--classmap-authoritative`); otherwise only `classmap` autoload rules
load. A compile-time fatal error in any classmap class fails the boot;
`APP_OPCACHE_WARMUP=false` restores loading on first use.

The [amphp runtime guide](https://kinetis.dev/docs/amphp-runtime.html)
covers the database budget, readiness, draining, an image, and what
behaves differently when requests overlap in one process.
