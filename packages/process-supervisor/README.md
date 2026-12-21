<p align="center">
  <img src="logo.svg" alt="Kinetis" width="420">
</p>

<p align="center">
  <strong>kinetis/process-supervisor</strong>
  <br>
  <strong>Pre-fork process supervisor for Kinetis server adapters</strong>
</p>

<p align="center">
  <a href="https://packagist.org/packages/kinetis/process-supervisor"><img src="https://img.shields.io/packagist/v/kinetis/process-supervisor?label=version" alt="Packagist Version"></a>
  <a href="https://packagist.org/packages/kinetis/process-supervisor"><img src="https://img.shields.io/packagist/dt/kinetis/process-supervisor" alt="Packagist Downloads"></a>
  <a href="https://packagist.org/packages/kinetis/process-supervisor"><img src="https://img.shields.io/packagist/php-v/kinetis/process-supervisor" alt="PHP Version"></a>
  <a href="https://packagist.org/packages/kinetis/process-supervisor"><img src="https://img.shields.io/packagist/l/kinetis/process-supervisor" alt="License"></a>
  <a href="https://github.com/kinetis-dev/kinetis/actions/workflows/ci.yml"><img src="https://github.com/kinetis-dev/kinetis/actions/workflows/ci.yml/badge.svg" alt="CI"></a>
</p>

---

Part of [Kinetis](https://kinetis.dev/), a non-blocking PHP framework for
API-first applications, developed in the
[kinetis-dev/kinetis](https://github.com/kinetis-dev/kinetis) monorepo.

A runtime-neutral pre-fork supervisor with file-descriptor dispatch,
used by the Kinetis server runtimes
[`kinetis/http-server`](https://github.com/kinetis-dev/http-server) and
[`kinetis/amphp-adapter`](https://github.com/kinetis-dev/amphp-adapter).
An application does not install it directly.

The parent process binds the one listening socket, forks the server
processes and accepts every connection. Each child asks for one
connection at a time over its own Unix socket pair, and the parent
sends the accepted descriptor (`SCM_RIGHTS`) to the asking child that
holds the fewest open connections. The parent restarts a child that
dies, with a growing delay for one that fails to boot, and on `SIGTERM`
or `SIGINT` closes the listener, forwards `SIGTERM` and waits for the
children to drain. A child whose parent goes away without stopping it
(killed, or ended by a signal it does not handle) sees its channel
close and drains the same way, within `APP_SHUTDOWN_TIMEOUT`, then
exits.

| Class | Role |
|---|---|
| `Supervisor` | The parent: bind, fork, dispatch, restart, drain |
| `DispatchChannel` | A child's end of its channel, on the Revolt event loop: asks for and receives connections, and reports closed ones |
| `ServerConfig` | The server settings, validated before the fork: `APP_HOST`, `APP_PORT`, `APP_CORES`, `APP_MAX_CONNECTIONS`, `APP_SHUTDOWN_TIMEOUT` and `APP_OPCACHE_WARMUP`, and the two kinetis/http-server reads, `APP_KEEPALIVE_TIMEOUT` and `APP_WRITE_TIMEOUT` |

It runs on PHP `>=8.5 <8.7` and needs `ext-pcntl`, `ext-posix` and
`ext-sockets`. Nothing may start the Revolt event loop, open a database
connection or start telemetry before the fork; the supervisor refuses
to fork once the loop exists.

The [Kinetis HTTP server guide](https://kinetis.dev/docs/kinetis-http-server.html)
describes the supervision a deployment sees.
