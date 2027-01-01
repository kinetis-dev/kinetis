<p align="center">
  <img src="logo.svg" alt="Kinetis" width="420">
</p>

<p align="center">
  <strong>kinetis/skeleton</strong>
  <br>
  <strong>The smallest possible runnable Kinetis application</strong>
</p>

<p align="center">
  <a href="https://packagist.org/packages/kinetis/skeleton"><img src="https://img.shields.io/packagist/v/kinetis/skeleton?label=version" alt="Packagist Version"></a>
  <a href="https://packagist.org/packages/kinetis/skeleton"><img src="https://img.shields.io/packagist/dt/kinetis/skeleton" alt="Packagist Downloads"></a>
  <a href="https://packagist.org/packages/kinetis/skeleton"><img src="https://img.shields.io/packagist/php-v/kinetis/skeleton" alt="PHP Version"></a>
  <a href="https://packagist.org/packages/kinetis/skeleton"><img src="https://img.shields.io/packagist/l/kinetis/skeleton" alt="License"></a>
  <a href="https://github.com/kinetis-dev/kinetis/actions/workflows/ci.yml"><img src="https://github.com/kinetis-dev/kinetis/actions/workflows/ci.yml/badge.svg" alt="CI"></a>
</p>

---

Part of [Kinetis](https://kinetis.dev/), a non-blocking PHP framework for
API-first applications, developed in the
[kinetis-dev/kinetis](https://github.com/kinetis-dev/kinetis) monorepo.

One controller, one route, a welcome page, on nginx + PHP-FPM. Meant to
be copied and grown from, not run as-is.

In the development stack this skeleton ships (`docker compose up`,
below), a code change takes effect on your very next request with no
container restart. Production does not rediscover source on every
request that way; see [Deploying it](#deploying-it).

It also arrives ready for AI-driven development. There is no generic
dashboard and no prebuilt scaffold to grow out of: instead
[`kinetis/orbitron`](https://github.com/kinetis-dev/orbitron) is
installed as a development dependency, wired to your own MCP-capable
coding agent, so the agent builds against the Kinetis packages and
versions this project actually has, and reads the Kinetis
documentation for those installed releases over the same connection.

## Running it

```sh
docker run --rm -v "$PWD":/app -w /app composer:2.11 \
    create-project --no-install kinetis/skeleton my-app
cd my-app
cp .env.example .env
docker compose up --build
```

Then open [http://localhost:8080](http://localhost:8080). Docker is the
only thing you need: the containers install the dependencies and run
the app, so no PHP or Composer has to exist on the host. (`--no-install`
is what keeps it that way: it fetches the project without resolving
dependencies, which `docker compose up` then does inside the container
it will run them in.)

The project is yours from that point on. `docker-compose.yml` mounts it
at `/app`, and every path the containers read is inside it.

PHP errors are logged rather than displayed, so a response stays the
framework's own document with its own status code. The diagnostic is in
the `app` container's log:

```sh
docker compose logs -f app
```

## Deploying it

The development stack above is not a deployment. Build the release or
image in this order:

```sh
composer install --no-dev --optimize-autoloader
php vendor/bin/kinetis build
```

then start workers against the generated artifact. The compiled cache
must be created in the built release or image itself: an existing
valid `.kinetis-cache/compiled.php` is used as-is and is not checked
against the source that produced it. See
[kinetis.dev/docs/caching.html](https://kinetis.dev/docs/caching.html)
for the complete build and artifact contract.

## Building it with an AI coding agent

Start the stack, open your agent in this directory, and describe what
you want built. `AGENTS.md` is the contract it works to: on the
earliest turn where the `orbitron` tools and resources are listed
(the first turn, or a later one, once the stack is up, the client has
reconnected, and the server is approved), it initializes Orbitron
before anything else, so it works from this project's real installed
versions and verified layout rather than from recalled framework
trivia. It cannot initialize between turns, so it checks again on every
turn until they are listed. A question about setup or these
instructions can still be answered while that connection comes up;
every other request, application work included, waits for it.

That initialization follows the order starting the server needs:

1. **Complete the stack's initial setup**: `docker compose up --build
   -d`, so the `app` image is built and its shared vendor volume is
   populated. The MCP server runs in a disposable container derived from
   that image, not in `app` itself. On a fresh clone the launcher can do
   this part itself, but its first launch then takes as long as the
   build and the install.
2. **Reload, restart or reconnect the client** when this configuration
   arrived or changed after the session started, or when an earlier
   launch failed before the stack's initial setup completed. A
   client launches one server process per session, and Docker itself
   stopping or the client's own termination always end it; nothing the
   agent can do from inside that session brings it back. An `app`
   restart, recreation or rebuild does not end it: the server does not
   run inside that container. A complete `docker compose down` is
   outside that guarantee either way: on Compose v5.5.1, a live
   session keeps the project network in use, so `down` can remove `app`,
   leave the session alive, and still exit nonzero over that network
   being in use. End the client session first when you need a
   complete teardown.
3. **Approve the project-local `orbitron` server** under your client's
   own policy; see [Trust and approval](#trust-and-approval).
4. The agent confirms the `orbitron` tools and resources, reads
   `kinetis://orbitron/context` and `kinetis://docs/agent-workflow`,
   calls `orbitron_inspect`, confirms the `checkoutRoot` it reports is
   this checkout's `pwd -P`, and calls `orbitron_verify`.
5. It reports readiness in one line and gets on with your request:

   ```
   Orbitron ready: kinetis/framework <installed-version>, layout pass (App\, App\Tests\).
   ```

An agent with a shell does step 1 itself. Steps 2 and 3 are yours: it
cannot reconnect the server process it is running inside, and it cannot
grant its own approval. When any step fails it is required to stop, name
the step, quote the exact error, and bring you to
[Diagnostics](#diagnostics) rather than guess. A refusal to start is the
contract working.

### What is checked in for that

Already correct for whatever path you cloned into:

- `AGENTS.md`: the agent contract, and the only place it is written.
  `CLAUDE.md` and `GEMINI.md` are one-line imports of it.
- `bin/orbitron-mcp` plus one config file per client: `.mcp.json`,
  `.codex/config.toml` and `.gemini/settings.json`. Each registers one
  stdio MCP server named `orbitron`, launched as `./bin/orbitron-mcp`.

`bin/orbitron-mcp` runs `docker compose --progress quiet run --rm -T --no-deps
--entrypoint sh -e KINETIS_ORBITRON_CHECKOUT_ROOT=<checkout> app`, which
execs `php vendor/bin/kinetis-orbitron-mcp`, against this project's own
directory:
a disposable container built from `app`'s own image, sharing its project
and vendor mounts but not its process lifecycle, so restarting,
recreating or rebuilding `app` does not disconnect an established
session. `--entrypoint sh` skips the skeleton entrypoint's `composer
install` on every launch, and `--no-deps` keeps a generic project from
starting services it does not need. On a fresh clone the launcher sets
itself up: it copies a missing `.env` from `.env.example`, and when the
vendor volume has never been populated it runs `composer install` under
the entrypoint's own `vendor/.install.lock`, with its output on stderr,
so it never writes the tree while `app` does. The container sees every checkout as `/app`, so
`<checkout>` is this checkout's physical host path, which
`orbitron_inspect` reports back as `checkoutRoot`. The server still
lives next to the code it reports on, so your host still needs no PHP
and no Composer, and the agent needs no absolute path.

That one server is the whole registration. The Kinetis documentation
pages arrive on the same connection as `kinetis://docs/*` resources,
fetched by [`kinetis/mcp-docs`](https://kinetis.dev/docs/mcp-docs.html)
from inside it; there is no second server to configure, and
`kinetis://docs/agent-workflow` is where the agent starts. It reads a
page with the same package's `kinetis_read_doc` tool from line 1,
continuing only while the section it was routed to is unresolved; the
whole-page resources stay available for when a complete page is what it
needs. Those pages are served at the release this project has
installed; a page served from Kinetis `main` instead says so in its
`ref` and `warnings` and can be newer than that release, so
`orbitron_inspect` and the four installed-source tools
(`orbitron_read_package_source` for a bounded
line window of one installed package's own file,
`orbitron_search_package_source` for the lines of one such file that
contain a literal string, `orbitron_search_package_source_tree` for the
lines of a bounded directory tree of such a package that contain one,
and `orbitron_list_package_source` for the
direct children of one directory of such a package, all read live over
that same connection) stay the authority for anything
version-sensitive. Any package this project installed is readable that
way, so the same four calls settle a third-party dependency's exact
behavior as well as a `kinetis/*` one; `orbitron_inspect` names the
`kinetis/*` packages, and `composer.lock` names every other. An agent
with that MCP connection reads the package's own `composer.json` first.
When the file is known, it searches that file and reads a window around
a reported line. When only the package is known, it searches the
package tree, narrows the query or path when `hasMore` is `true`, and
narrows the path, most commonly to `src`, on a `package_search_oversize`
refusal. It lists a directory when the layout itself is what it needs. A `hasMore: true`
from a window or a file search is a success, not a refusal: the agent
continues from `endLine + 1`, or from the last reported match line plus
one, before treating the file as exhausted. It reaches
`vendor/<vendor>/<package>` only when none of those yields a file or a
call is refused. `vendor/` is a Docker volume, so that means reading it
inside the container. A shell-only agent has no such call to make and
reads it in the container from the start.

### What you get from the archive

`composer create-project` hands you everything in this package except
three files, which are how it is published rather than part of an
application: `.gitattributes`, `composer.lock` and
`docker-compose.monorepo.yml`. What that leaves is the application and
the means to check it: `tests/` with the welcome controller's test,
`phpunit.xml`, `phpstan.neon` at level `max` with strict rules and
three Kinetis rules registered, and `psalm.xml` for taint analysis.

### Verifying a change

The tools run inside the container, over the project at `/app`:

```sh
docker compose exec app vendor/bin/phpunit
docker compose exec app vendor/bin/phpstan analyse
docker compose exec app vendor/bin/psalm --taint-analysis
```

`phpstan.neon` runs PHPStan at level `max`, includes
`phpstan/phpstan-strict-rules`, and turns on `checkImplicitMixed`,
`checkMissingOverrideMethodAttribute`, `checkMissingCallableSignature`,
`reportPossiblyNonexistentGeneralArrayOffset` and
`reportPossiblyNonexistentConstantArrayOffset`. It also adds three rules
a general-purpose analyser has no reason to carry.
`NoStaticPropertiesRule` flags a `static` property, which survives every
request the worker goes on to handle; `NoBlockingIoRule` flags a call
that waits synchronously instead of yielding, holding the event loop and
everything else on it until it returns; `NoProcessGlobalsRule` flags
`exit`, the request superglobals, the SAPI `header()`, cookie and
session functions, which bypass the PSR-7 request and response, and the
connection-state functions `connection_aborted()`, `connection_status()`
and `ignore_user_abort()`. A request asks whether its client has left
through `Kinetis\Runtime\ClientConnectionInterface::isGone()`; see
[When the client leaves](https://kinetis.dev/docs/runtime-adapters.html#runtime-client-connection).

Psalm is there for `--taint-analysis` only; type strictness is
PHPStan's, so `psalm.xml` stays at `errorLevel="8"`. The analysis
follows request input, including what the PSR-7 request returns, into a
sink. Kinetis's SQL entry points are sinks: `SqlLink::query()` and
`execute()` for the SQL text, never the bound parameters, and the query
builder's `selectRaw()`, `whereRaw()`, `groupByRaw()`, `havingRaw()` and
`orderByRaw()` fragments. A request value concatenated into one of them
is reported as `TaintedSql`; bind it as a parameter instead. The markup
of `HtmlResponse::create()` is an HTML sink: a request value in it is
reported as `TaintedHtml`; escape it with `htmlspecialchars()`.

These analysers are guardrails over specific mistakes, not a complete proof of
persistent-worker correctness. `AGENTS.md` asks for a closing pass by
hand as well (request-scoped state stays request-scoped, waits yield,
credentials stay where they belong, and the documentation still matches
the behavior) and, at a material milestone, a re-read of this README's
framing for application-specific claims the work made false. The reusable
Kinetis and Orbitron setup reference stays unless the implementation
actually invalidated it.

### Trust and approval

The checked-in files register a server and configure nothing else: no
credential, no trust override, no preapproved tool. Whatever trust and
approval policy your client already runs under is what applies, and it
differs by client: Claude Code prompts about a project-scoped
`.mcp.json` in an interactive session (its documented non-interactive
and policy-managed modes can behave differently), Codex reads
`.codex/config.toml` only for a trusted project, and Gemini CLI may
ignore workspace settings in an untrusted workspace, where an omitted
server `trust` leaves that server's default `false`.

Reload or restart the client when this configuration was added or
changed after the current session started, or when its tool catalog has
not picked the server up yet.

### Client differences

The launcher and the contract are the same everywhere. What differs is
where a client looks and what its own trust boundary is:

| Client | Reads instructions from | Project MCP configuration |
|---|---|---|
| Claude Code | `CLAUDE.md` (imports `AGENTS.md`) | `.mcp.json`, subject to its project-server prompt in an interactive session |
| Codex | `AGENTS.md` | `.codex/config.toml`, read for a trusted project |
| Gemini CLI | `GEMINI.md` (imports `AGENTS.md`) | `.gemini/settings.json`, subject to workspace trust |
| Any other MCP-capable client | `AGENTS.md` | register `./bin/orbitron-mcp` as a stdio server named `orbitron` |

A client that reads none of those three file names still works: point it
at `AGENTS.md` yourself and register the launcher the way it registers
any stdio server.

### Without MCP

The three documents are commands too, so an agent that can only run a
shell (or you, reading them yourself) has all of them:

```sh
docker compose exec app vendor/bin/kinetis orbitron:context
docker compose exec app vendor/bin/kinetis orbitron:inspect
docker compose exec app vendor/bin/kinetis orbitron:verify
```

None of them writes to the project. Inside the container, `orbitron:inspect` reports `/app` as both
`projectRoot` and `checkoutRoot`: it names the container's view, not
the host checkout.
See [Appendix: Orbitron](https://kinetis.dev/docs/appendix-orbitron.html)
for every document's shape and exit code.

### Diagnostics

**The server fails to start on a fresh clone.** `bin/orbitron-mcp`
launches a disposable container from the `app` service's image, so its
first launch builds that image when it is absent and installs the
dependencies into an empty vendor volume, and a client whose server
start-up timeout is shorter reports it as failed. Bring the stack up
from this directory and restart the client:

```sh
docker compose up --build -d
docker compose ps
```

**An `app` restart, recreation or rebuild does not disconnect
Orbitron.** The MCP process runs in its own disposable container, not
inside `app`, so `docker compose restart app`, `docker compose up
--build -d app`, or any `app` recreation leaves an established session
connected. There is nothing to do here.

**The server was there and is gone.** A Docker shutdown, or the client
itself ending its own process, removes the one-off container and
requires the client to launch or connect again. The stack itself can
still be healthy.

**`docker compose down` exits nonzero over a network still in use.** A
live Orbitron session keeps its one-off container attached to the
project network, so `down` can remove `app` and then fail on the
network:

```text
Network <project>_default Resource is still in use
```

End or close the client session so its one-off container is disposed,
then run `down` again; it completes once nothing still holds the
network. Relaunch the client once the stack is back up.

**The server shows as disconnected.** Run the launcher yourself. It is
an ordinary command, and a working server answers a handshake on stdin:

```sh
printf '%s\n' '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"manual","version":"0"}}}' \
    | ./bin/orbitron-mcp
```

A JSON-RPC result naming `kinetis-orbitron-mcp` means the bridge and the
server are both fine, and what remains is client-side: its trust and
approval policy, or a tool catalog that has not picked the server up
since the configuration arrived.

**A dependency change needs no restart.** Orbitron reads this project's
generated inventory again for every package-aware call, so nothing needs
restarting after a successful dependency change such as this one:

```sh
docker compose exec app composer require kinetis/orm
```

After it, the next `orbitron_inspect`, `orbitron_verify`, or
installed-source call already sees it. This is not one of the restart cases above: those
are new or changed MCP configuration, a launch attempted before the
stack's initial setup completed, and Docker itself stopping.

**`orbitron_verify` reports an error.** The `code` in each failed check
names the outcome. This project ships the layout Orbitron admits (one
`autoload.psr-4` prefix mapped to `src/`, one `autoload-dev.psr-4`
prefix mapped to `tests/`), so an error here means `composer.json` has
moved away from it.
[Appendix: Orbitron](https://kinetis.dev/docs/appendix-orbitron.html#orbitron-verify)
lists every code.

## Using this as a starting point

Start editing what you just created. The whole app is
`src/Http/WelcomeController.php` (one route) and `public/index.php`,
which is the Composer autoloader plus one
`Kinetis\Runtime\HttpStartup::run()` call; the framework owns the
startup program itself. Add your own controllers anywhere under `App\`;
Kinetis discovers them automatically.

Looking for a larger, more realistic example, with a database, a queue,
scheduled commands, real-time updates? See
[`kinetis/pingpong`](https://github.com/kinetis-dev/pingpong).

## Working on this package itself

This package is developed in the
[kinetis-dev/kinetis](https://github.com/kinetis-dev/kinetis) monorepo
and published from it; `kinetis-dev/skeleton` is the split mirror the
commands above install from. Inside the monorepo, `composer.json` still
carries the `path` repositories that resolve `kinetis/framework`,
`kinetis/orbitron`, `kinetis/mcp-docs` and `kinetis/mcp-protocol` from
sibling checkouts, so the stack needs the override that mounts them.
`bin/orbitron-mcp` runs a plain `docker compose run` with no `-f` of its
own, so put the override in this clone's local `.env` instead of passing
it on the command line:

```sh
echo 'COMPOSE_FILE=docker-compose.yml:docker-compose.monorepo.yml' >> .env
docker compose up --build
```

Container paths are `/app` either way; that override adds mounts and
changes nothing else. `docker-compose.monorepo.yml` is one of the three
files `composer create-project` leaves out of a released skeleton, so
this is monorepo contributor setup only: never add this override to
`bin/orbitron-mcp` or to the released `.env.example`.

## License

MIT. See [LICENSE](LICENSE).
