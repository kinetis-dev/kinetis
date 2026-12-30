---
myst:
  html_meta:
    description: "Kinetis is an AI-native PHP framework built for persistent workers and non-blocking I/O, with a native MCP server, Orbitron for your coding agent, and in-worker Neuron agents for agentic applications."
---

# Kinetis

<style>
.bd-article section > p > strong:only-child { color: #D97706; }
html[data-theme="dark"] .bd-article section > p > strong:only-child { color: #F59E0B; }
</style>

*Persistent Workers, Non-Blocking I/O.*

**Optimized for long-running processes, but equally snappy on PHP-FPM and serverless environments. One codebase: any runtime.**

- Typed requests and responses.
- OpenAPI generated from your code rather than maintained beside it.
- Request-level concurrency over non-blocking I/O.
- Native Model Context Protocol (MCP) server, one install away.
- AI native from the first command: Orbitron equips the AI coding agent
  you already use.
- Agentic applications: Neuron agents run inside the same non-blocking
  worker and call your application's own MCP tools.

## How Kinetis works

**Discovered, not registered**

Controllers, console commands, event listeners, global middleware, and
MCP tools are found by their attributes anywhere under your own
namespace. There is no provider class, route file, or listener map to
keep in step with the code.

**Compiled for production**

Development discovers from source on every boot. `kinetis build`
compiles the result into one `.kinetis-cache/compiled.php` artifact in
the deploy step, so a production boot reads a file instead of scanning
code. See {doc}`caching`.

**Safe in a long-running process**

Application services come from the container, application-scoped or
created fresh for each request. Configuration is typed and read once at
boot. Three bundled PHPStan rules flag the mistakes that break a
persistent worker: a `static` property ({doc}`container`), a call that
blocks the event loop ({doc}`concurrency`), and a reach into
superglobals or the SAPI ({ref}`process-globals`).

**A small core, opt-in packages**

The framework holds the runtime-neutral core. Databases, queues, auth,
storage, search, and runtime adapters are separate packages you install
when you need them, and the framework depends on none of them.

## What you get

**Write an endpoint, get the rest**

- Routes, request binding, and validation declared with native PHP
  attributes: no YAML, no XML, no config file to keep in step with the
  code.
- Typed DTOs in and out. A malformed request is an RFC 9457 `422`
  carrying every violation at once, before your controller runs.
- OpenAPI 3.1 and a Swagger UI generated from the same
  attributes. Nothing to write, nothing to update.

**True request-level concurrency**

- Real concurrency on PHP Fibers: run four queries, an HTTP call, and a
  cache read side by side and wait once.
- Native MySQL, MariaDB, and Postgres drivers that suspend instead of
  blocking, with connection pooling and TLS.
- A Revolt-native HTTP client, Redis (cluster) client, and filesystem layer, so
  nothing in the request path quietly blocks the others.

**More functionality in separate packages**

- **Data**: a fluent query builder with pagination, database migrations,
  and request-scoped transaction safety.
- **Background work**: queues on Redis, SQL, Amazon SQS, or RabbitMQ,
  with retries, delays, priorities, graceful shutdown, and failed jobs
  kept for retry.
- **Auth**: bearer tokens or JWT, refresh tokens, per-token
  revocation, and passkey sign-in into a cookie session.
- **Web essentials**: sessions with CSRF protection, cross-origin request
  protection, rate limiting, CORS, security headers, and a body-size cap,
  all opt-in middleware.
- **Infrastructure**: file storage on local disk or S3, mail, signed
  webhooks with retries and an SSRF guard, string encryption with key
  rotation, OpenSearch, AWS request signing, and OpenTelemetry tracing
  that spans your queue workers too.

**Built for agents, not adapted for them**

- A native Model Context Protocol server (`kinetis/mcp`), over stdio or
  HTTP: installing the package is the whole setup.
- Tools and resources declared with attributes and validated exactly like
  HTTP routes: one definition, two audiences.
- Orbitron (`kinetis/orbitron`), the development-only harness that hands
  your own coding agent this project's Kinetis context, its installed
  package inventory and a layout verification,
  from a shell or, over MCP, also the exact source of any package this
  project has installed. See {doc}`orbitron`.
- These docs as MCP resources, whole, as bounded line windows or through
  a literal search of one page, so an agent reads the framework's
  documentation instead of recalling it.
  Orbitron serves them on its own connection, and `kinetis/mcp-docs`
  (which owns the catalogue and the fetch) installs on its own for
  documentation without the harness. See {doc}`mcp-docs`.

## Long-running or classic, same code

Kinetis ships its own HTTP server: pure PHP on the Revolt event loop,
with no web server in front, where each warm process serves many
requests at once ({doc}`kinetis-http-server`). The AMPHP runtime,
FrankenPHP worker mode and RoadRunner are supported alternatives. **The same application code runs
unchanged under classic nginx and PHP-FPM**, and on AWS Lambda via Bref,
because the runtime is an adapter Kinetis talks to, not an assumption
baked into the framework. Deploy the way you deploy today, and move to a
persistent worker when it suits you.

## Built to a standard you can check

Every change runs through
[GitHub Actions](https://github.com/kinetis-dev/kinetis) before it merges:
PHPUnit, PHPStan, Psalm with taint analysis, mutation testing via
Infection, and integration tests against real MySQL, MariaDB, Postgres,
Redis, RabbitMQ, and LocalStack rather than mocks.
[SonarQube Cloud](https://sonarcloud.io/project/overview?id=kinetis-dev_kinetis)
rates the project A for security, reliability, and maintainability, with
test coverage above 90%. The benchmarks are
[public and reproducible](benchmarks.md), infrastructure included.

## Start here

````{grid} 1 2 2 2
:gutter: 3

```{grid-item-card} Tutorial
:link: tutorial
:link-type: doc

Start here. Install Kinetis, write a controller, then build a real-time
application on it: a database, a queue, a scheduled command, live
updates over a WebSocket, and a tool an AI agent can call.
```

```{grid-item-card} Core Concepts
:link: core-concepts
:link-type: doc

The runtime-agnostic Kernel, the request lifecycle, and why persistent
workers change the rules.
```

```{grid-item-card} Routing & Validation
:link: routing-validation
:link-type: doc

Attribute-based routes, typed DTOs, constraint validation, and zero-config
OpenAPI.
```

```{grid-item-card} Concurrency
:link: concurrency
:link-type: doc

Run a database query, an HTTP call, and a cache read side by side inside
one request, instead of one after another.
```

```{grid-item-card} Build it with an AI agent
:link: orbitron
:link-type: doc

Kinetis does not force every application through a generic dashboard or
prebuilt scaffold. Orbitron instead equips the MCP-capable coding agent
you already use with Kinetis context, project inspection, verification
and this documentation: one server to register,
so it builds against the packages and versions actually installed.
Orbitron contains no model: you bring the agent.
```
````


```{toctree}
:maxdepth: 2
:caption: Start here
:hidden:

Home <self>
tutorial
core-concepts
```

```{toctree}
:maxdepth: 2
:caption: Building an application
:hidden:

config
bootstrapping
routing-validation
middleware
events
cli
testing
views
i18n
```

```{toctree}
:maxdepth: 2
:caption: Working with data
:hidden:

persistence
query-builder
orm
domain-models
event-sourcing
migrations
```

```{toctree}
:maxdepth: 2
:caption: Background work
:hidden:

queue
queue-redis
queue-sql
queue-sqs
queue-rabbitmq
queue-failed-jobs
scheduler
workflows
```

```{toctree}
:maxdepth: 2
:caption: Authentication and sessions
:hidden:

auth
auth-jwt
session
passkeys
authorization
encryption
```

```{toctree}
:maxdepth: 2
:caption: Runtime and performance
:hidden:

kinetis-http-server
amphp-runtime
runtime-adapters
event-loop-extension
concurrency
caching
performance-tuning
benchmarks
```

```{toctree}
:maxdepth: 2
:caption: Observability
:hidden:

logging
telemetry
```

```{toctree}
:maxdepth: 2
:caption: Integrations
:hidden:

storage
storage-s3
mailer
broadcasting
webhooks
revolt-http-client
redis
search-engines
search-opensearch
search-elasticsearch
aws-sigv4
neuron
neuron-durable
```

```{toctree}
:maxdepth: 2
:caption: AI agents
:hidden:

mcp
mcp-tasks
mcp-docs
orbitron
```

```{toctree}
:maxdepth: 2
:caption: Reference
:hidden:

reference
container
appendix-configuration
appendix-runtime
appendix-testing
appendix-observability
appendix-routing-validation
appendix-middleware
appendix-database
appendix-query-builder
appendix-redis
appendix-queue
appendix-sessions
appendix-authentication
appendix-storage
appendix-search
appendix-http-client
appendix-aws-sigv4
appendix-mcp
appendix-mcp-docs
appendix-orbitron
appendix
appendix-packages
appendix-ci
appendix-contributing
```
