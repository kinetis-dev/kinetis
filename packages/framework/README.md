<p align="center">
  <img src="logo.svg" alt="Kinetis" width="420">
</p>

<p align="center">
  <strong>The non-blocking PHP framework for API-first applications</strong>
  <br>
  <strong>Runs on persistent-worker runtimes, with AI agents as first-class API clients</strong>
</p>

<p align="center">
  <a href="https://packagist.org/packages/kinetis/framework"><img src="https://img.shields.io/packagist/v/kinetis/framework?label=version" alt="Packagist Version"></a>
  <a href="https://packagist.org/packages/kinetis/framework"><img src="https://img.shields.io/packagist/dt/kinetis/framework" alt="Packagist Downloads"></a>
  <a href="https://packagist.org/packages/kinetis/framework"><img src="https://img.shields.io/packagist/php-v/kinetis/framework" alt="PHP Version"></a>
  <a href="https://packagist.org/packages/kinetis/framework"><img src="https://img.shields.io/packagist/l/kinetis/framework" alt="License"></a>
  <a href="https://github.com/kinetis-dev/kinetis/actions/workflows/ci.yml"><img src="https://github.com/kinetis-dev/kinetis/actions/workflows/ci.yml/badge.svg" alt="CI"></a>
</p>

---

This is the [Kinetis](https://kinetis.dev/) framework itself, developed
in the [kinetis-dev/kinetis](https://github.com/kinetis-dev/kinetis)
monorepo; every satellite package below is split out of that same
monorepo into its own repository.

Kinetis targets the same class of application a modern API is expected to
be: typed request and response contracts, OpenAPI described automatically
rather than hand-maintained, non-blocking under concurrent load, and
native support for AI agents as first-class API clients.

Attribute-driven routing and validation replace config files to keep in
sync with the code:

```php
use Kinetis\Http\Attributes\Body;
use Kinetis\Http\Attributes\Post;

final readonly class UserController
{
    #[Post('/users', status: 201)]
    public function store(#[Body] CreateUserRequest $data): UserResponse
    {
        return new UserResponse(name: $data->name, email: $data->email);
    }
}
```

Request-scope isolation is an enforced guarantee rather than a
convention. Speed comes from two places: Fiber-based concurrency over a
Revolt event loop, and ahead-of-time compilation (`kinetis build`) so a
request in production pays reflection's cost once rather than on every
request it serves.

Kinetis ships its own HTTP server,
[`kinetis/http-server`](https://kinetis.dev/docs/kinetis-http-server.html):
pure PHP on the Revolt event loop, with no web server in front, where
each process boots once and serves many requests at once.
[`kinetis/amphp-adapter`](https://kinetis.dev/docs/amphp-runtime.html),
[FrankenPHP](https://frankenphp.dev) worker mode and RoadRunner are
supported alternatives, and the same
application code also runs correctly under classic PHP-FPM and AWS Lambda
(via Bref): the runtime is an adapter Kinetis talks to, not an assumption
baked into the framework itself.

## Highlights

- **Runtime-adapter architecture**: `kinetis/http-server`'s
  `vendor/bin/kinetis-serve` serves the application, many requests at
  once per process, and `kinetis/amphp-adapter`'s
  `vendor/bin/kinetis-amphp` does the same on AMPHP's HTTP server. The same `public/index.php`
  runs unmodified under FrankenPHP, RoadRunner, PHP-FPM, or AWS Lambda;
  `RuntimeDetector` picks the right adapter with zero configuration.
- **A readiness probe on every runtime**: `GET /__kinetis/ready` runs
  the dependency checks packages and your `bootstrap.php` register and
  answers `200` or `503`. See [Liveness and
  readiness](https://kinetis.dev/docs/runtime-adapters.html#liveness-and-readiness).
- **A two-tier container** (`AppScope` + `RequestScope`) that makes
  request-scope isolation an enforced guarantee, not a convention, backed
  by a PHPStan rule that bans stray `static` state.
- **Attribute-based routing, validation, and OpenAPI**: typed DTOs
  validated before your controller ever runs, with a zero-config Swagger
  UI at `/openapi`. A route's `where` map decides which text a
  placeholder admits: `where: ['page' => '.*']` lets `{page}` capture a
  path tail. See [Route
  constraints](https://kinetis.dev/docs/routing-validation.html#route-constraints).
- **Fiber-based concurrency** (`Kinetis\Async\concurrently()`) over Revolt,
  plus Revolt-native MySQL and Postgres drivers, and a Redis transport
  ([`kinetis/redis`](https://github.com/kinetis-dev/redis)) that never
  replays a command it could not confirm.
- **A native MCP server** ([`kinetis/mcp`](https://github.com/kinetis-dev/mcp)): stdio and Streamable HTTP
  transports, so an AI agent can call your application's own tools and
  resources the same way it calls anything else. Installing the package
  is the whole setup.
- **A PSR-14 event dispatcher**: attribute-driven listener registration,
  with `ShouldQueue` for deferring a listener onto a queue instead of
  running it inline. Core dispatches `Kinetis\Console\Events\CommandFailed`
  when a `vendor/bin/kinetis` command throws; see
  [kinetis.dev/docs/events.html](https://kinetis.dev/docs/events.html)
  for the full list across every package.
- **Production AOT caching**: routes, validation plans, commands, and
  event listeners compiled once (`bin/kinetis build`). A boot-and-die runtime
  skips re-registering everything from scratch on every request; even a
  persistent worker skips the per-dispatch reflection cost that otherwise
  recurs on every single request regardless.

## Installation

```sh
composer require kinetis/framework
```

Requires PHP 8.5 or 8.6. See the [Tutorial](https://kinetis.dev/docs/tutorial.html)
for a complete walkthrough, and
[Runtime Adapters](https://kinetis.dev/docs/runtime-adapters.html) for
choosing a runtime.

## Configuration

Core reads from the environment (or a `.env` file at the project root)
via `Kinetis\Config`:

**Running under FrankenPHP or PHP-FPM requires `enable_post_data_reading=0`**
in the SAPI's `php.ini`. Kinetis reads and bounds the request body itself;
left on, PHP parses form bodies before any Kinetis code runs, truncating
them at its own limits and leaving `php://input` empty. The bridge refuses
to serve a request without it rather than running on a body PHP already
consumed; see
[Runtime Adapters](https://kinetis.dev/docs/runtime-adapters.html).

| Key | Default | Purpose |
|---|---|---|
| `APP_ENV` | `production` | `development` (the exact name, ignoring case) selects live discovery; unset or any other name selects the AOT cache. |
| `MAX_BODY_SIZE` | `2097152` | Request-body cap in bytes, enforced against declared `Content-Length` and actual bytes read, by the Kernel's own `RequestBodyMiddleware` for every request body. One `Kinetis\Http\Form\FormLimits` instance, built from this value once, is what it reads. |
| `TRUSTED_PROXIES` | none | Comma-separated addresses/CIDR ranges whose `X-Forwarded-Proto`/`X-Forwarded-For` are believed. Empty means no peer is an edge and neither header is read, the safe default for a directly reachable listener. |
| `IDEMPOTENCY_TTL_SECONDS` | `86400` | How long `IdempotencyMiddleware` keeps and replays a completed response. |
| `IDEMPOTENCY_LOCK_SECONDS` | `60` | How long a request's lock on its key lasts; must exceed the longest handler. |
| `IDEMPOTENCY_MAX_RESPONSE_BYTES` | `1048576` | The largest response body it stores for replay. |
| `ROUTE_DISCOVERY_PATHS` | none | Restricts the HTTP-controller scan to comma-separated sub-paths, relative to each PSR-4 base directory. |
| `COMMAND_DISCOVERY_PATHS` | none | The same, for CLI commands. |
| `MIDDLEWARE_DISCOVERY_PATHS` | none | The same, for global middleware and middleware groups. |
| `LISTENER_DISCOVERY_PATHS` | none | The same, for event listeners. |

Two more keys follow the `*_DISCOVERY_PATHS` convention without core
reading either: `MCP_DISCOVERY_PATHS` (`kinetis/mcp`) and
`BROADCAST_CHANNEL_DISCOVERY_PATHS` (`kinetis/broadcasting`).

Each package documents its own keys (`DB_*`, `REDIS_*`, `QUEUE_*`, ...)
in its own README; the full reference across every package is at
[kinetis.dev/docs/config.html](https://kinetis.dev/docs/config.html).

## Packages

Kinetis core ships as `kinetis/framework`. The project's other libraries
and runtime adapters are listed below. Each has its own dependencies,
repository, and README:

| Package | What it adds |
|---|---|
| [`kinetis/http-server`](https://github.com/kinetis-dev/http-server) | The Kinetis HTTP server, the recommended runtime: one PHP process serves many requests concurrently on Revolt, under a forking supervisor |
| [`kinetis/amphp-adapter`](https://github.com/kinetis-dev/amphp-adapter) | AMPHP HTTP server runtime: the same process model on AMPHP's HTTP/1.1 server |
| [`kinetis/auth`](https://github.com/kinetis-dev/auth) | Opaque Bearer-token authentication middleware |
| [`kinetis/auth-jwt`](https://github.com/kinetis-dev/auth-jwt) | Stateless JWT authentication (HS256/RS256), with optional per-token revocation |
| [`kinetis/authorization`](https://github.com/kinetis-dev/authorization) | Unopinionated ability-based authorization: `Gate` wraps any callable Policy check |
| [`kinetis/aws-sigv4`](https://github.com/kinetis-dev/aws-sigv4) | A PSR-18 decorator signing requests with AWS Signature V4, usable standalone |
| [`kinetis/bref-adapter`](https://github.com/kinetis-dev/bref-adapter) | AWS Lambda runtime adapter for Bref and API Gateway v2 payloads |
| [`kinetis/broadcasting`](https://github.com/kinetis-dev/broadcasting) | Real-time broadcasting through Pusher-protocol servers, a Mercure hub, or Centrifugo, with private and presence channel authorization |
| [`kinetis/cache-redis`](https://github.com/kinetis-dev/cache-redis) | Redis-backed PSR-16 cache for single-node, Cluster, and TLS deployments |
| [`kinetis/database-bridge`](https://github.com/kinetis-dev/database-bridge) | Kinetis wiring for [`kinetis/persistence`](https://github.com/kinetis-dev/persistence) and [`kinetis/orm`](https://github.com/kinetis-dev/orm): `DB_*` connections, SQL telemetry, and a lazy request-scoped `TransactionGuard` and `EntityManager` |
| [`kinetis/mailer`](https://github.com/kinetis-dev/mailer) | Mail sending through Symfony Mailer, with non-blocking API transports |
| [`kinetis/mcp`](https://github.com/kinetis-dev/mcp) | Native Model Context Protocol servers over stdio and Streamable HTTP |
| [`kinetis/mcp-docs`](https://github.com/kinetis-dev/mcp-docs) | The Kinetis documentation as MCP resources, plus a tool for a bounded line window of a page, served on its own or composed by [`kinetis/orbitron`](https://github.com/kinetis-dev/orbitron), framework-agnostic, with [`kinetis/mcp-protocol`](https://github.com/kinetis-dev/mcp-protocol) its only Kinetis dependency |
| [`kinetis/migrations`](https://github.com/kinetis-dev/migrations) | A thin database migration runner: raw SQL `up()`/`down()`, no schema-diffing |
| [`kinetis/neuron`](https://github.com/kinetis-dev/neuron) | Neuron AI agents on Kinetis: a non-blocking provider HTTP client, the application's MCP tools in process, browser streaming, and inference spans |
| [`kinetis/orm`](https://github.com/kinetis-dev/orm) | A data mapper over [`kinetis/query-builder`](https://github.com/kinetis-dev/query-builder): attributed entities, typed repositories, and a unit of work with change tracking and a transactional flush |
| [`kinetis/persistence`](https://github.com/kinetis-dev/persistence) | Runtime-matched MySQL/Postgres drivers and a transaction safety net, usable standalone |
| [`kinetis/query-builder`](https://github.com/kinetis-dev/query-builder) | A thin, parameterized SQL query builder for MySQL/Postgres, not an ORM |
| [`kinetis/queue`](https://github.com/kinetis-dev/queue) | A backend-agnostic background job queue; every backend lives in its own separate package |
| [`kinetis/queue-rabbitmq`](https://github.com/kinetis-dev/queue-rabbitmq) | A RabbitMQ backend for [`kinetis/queue`](https://github.com/kinetis-dev/queue) |
| [`kinetis/queue-redis`](https://github.com/kinetis-dev/queue-redis) | A Redis backend for [`kinetis/queue`](https://github.com/kinetis-dev/queue) |
| [`kinetis/queue-sql`](https://github.com/kinetis-dev/queue-sql) | A MySQL/Postgres backend for [`kinetis/queue`](https://github.com/kinetis-dev/queue) |
| [`kinetis/queue-sqs`](https://github.com/kinetis-dev/queue-sqs) | An Amazon SQS backend for [`kinetis/queue`](https://github.com/kinetis-dev/queue), non-blocking via [`kinetis/revolt-http-client`](https://github.com/kinetis-dev/revolt-http-client) |
| [`kinetis/redis`](https://github.com/kinetis-dev/redis) | Revolt-native Redis transport with non-replaying operations, deadlines, TLS, and Cluster routing, usable standalone |
| [`kinetis/revolt-http-client`](https://github.com/kinetis-dev/revolt-http-client) | Revolt-native Symfony HTTP client transport, usable standalone |
| [`kinetis/roadrunner-adapter`](https://github.com/kinetis-dev/roadrunner-adapter) | Persistent-worker runtime adapter for RoadRunner's Goridge/`PSR7Worker` protocol |
| [`kinetis/search`](https://github.com/kinetis-dev/search) | The search transport both engine packages build on, and one engine-neutral client interface over either |
| [`kinetis/search-elasticsearch`](https://github.com/kinetis-dev/search-elasticsearch) | Non-blocking Elasticsearch client construction, on [`kinetis/search`](https://github.com/kinetis-dev/search) |
| [`kinetis/search-opensearch`](https://github.com/kinetis-dev/search-opensearch) | Non-blocking OpenSearch client construction, on [`kinetis/search`](https://github.com/kinetis-dev/search) |
| [`kinetis/session`](https://github.com/kinetis-dev/session) | Cookie-backed sessions and CSRF protection with file, Redis, or SQL storage |
| [`kinetis/storage`](https://github.com/kinetis-dev/storage) | File storage on League Flysystem with an Amp File-backed local adapter |
| [`kinetis/storage-s3`](https://github.com/kinetis-dev/storage-s3) | Non-blocking S3 and S3-compatible backend for [`kinetis/storage`](https://github.com/kinetis-dev/storage) |
| [`kinetis/telemetry`](https://github.com/kinetis-dev/telemetry) | OpenTelemetry tracing: request spans, SQL/queue instrumentation |
| [`kinetis/views`](https://github.com/kinetis-dev/views) | Engine-neutral view rendering, safe logical names, HTML responses, and asset URLs |
| [`kinetis/views-latte`](https://github.com/kinetis-dev/views-latte) | Latte templates for [`kinetis/views`](https://github.com/kinetis-dev/views) |
| [`kinetis/views-php`](https://github.com/kinetis-dev/views-php) | Pure PHP templates for [`kinetis/views`](https://github.com/kinetis-dev/views) |
| [`kinetis/views-twig`](https://github.com/kinetis-dev/views-twig) | Twig templates for [`kinetis/views`](https://github.com/kinetis-dev/views) |

## Documentation

The full documentation is hosted at [kinetis.dev/docs](https://kinetis.dev/docs/).
Start with the [Tutorial](https://kinetis.dev/docs/tutorial.html)
or [Core Concepts](https://kinetis.dev/docs/core-concepts.html).

## Development

Kinetis is built and tested through Docker; `php` and `composer` are
never run on the host:

```sh
# tests
docker run --rm -v "$PWD":/app -w /app php:8.5.14-cli-alpine php vendor/bin/phpunit

# static analysis (PHPStan level max with strict rules)
docker run --rm -v "$PWD":/app -w /app php:8.5.14-cli-alpine php vendor/bin/phpstan analyse --no-progress
```

## License

Kinetis is open-sourced under the [MIT license](LICENSE).
