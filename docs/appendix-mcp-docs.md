# Appendix: MCP Documentation Server Reference

The mechanics behind {doc}`mcp-docs`: how the setup script decides it
may write to a directory, how installs and updates share that directory,
the methods and errors the server answers, the bounds on a page window
and a page search, which release a page is served at, and how a page
fetch is bounded and cached. The wire itself belongs to
`kinetis/mcp-protocol` and is described in {doc}`appendix-mcp`. For
setup and use, see {doc}`mcp-docs`.

"The install directory", "Install, verify and register" and "Updates"
describe `setup.sh`, which is how this package is registered as a server
of its own. The catalogue, protocol, window, search and fetch sections
below hold for either way it is reached: {doc}`orbitron` composes the
same `DocsApplication` in its own process, publishing these resources
and both tools beside its own and delegating every read to it, with no
installer, no update lock and no registration of its own.

## The install directory

`setup.sh` installs into `KINETIS_MCP_DOCS_DIR`, or `~/.kinetis-mcp-docs`
when it is unset. It accepts no argument, or `codex`, and nothing else.
Before writing anything it checks that the Docker daemon answers and
that the chosen client's CLI (`claude` or `codex`) is on `PATH`.

The directory must be absent, empty, or already carry the marker file
the script writes into every install it owns: `.kinetis-mcp-docs`, a
regular file holding exactly one fixed line. Ownership is that content,
not the name, so a symlink, a directory or different content under that
name is refused rather than reused, as is a path that exists and is not
a directory. A mistyped `KINETIS_MCP_DOCS_DIR` never has a
`composer.json` written into it.

Every Docker step runs the `composer:2.11` image as the invoking user's uid
and gid, with `HOME` and `COMPOSER_HOME` under `/tmp`, so nothing it
writes is owned by root and the host needs no PHP, Composer or `sudo`.

## Install, verify and register

One container holds an exclusive `flock` on `.update.lock` in the
install directory while it:

1. removes `composer.lock` and rewrites `composer.json` to require
   `kinetis/mcp-docs` `^1.0`;
2. runs `composer install`;
3. writes the current time to `.last-update-check`, only when the
   install succeeded.

The script then sends four messages through the command it is about to
register (`initialize`, `notifications/initialized`, `resources/list`,
and `resources/read` for `kinetis://docs/index`) and requires exactly
three responses carrying `serverInfo`, `resources` and `contents`. The
notification must draw nothing. The timestamp from step 3 turns that
run's update check into a no-op.

Registration names the server `kinetis-docs`. For Claude Code the script
removes an existing user-scope registration of that name and adds one at
user scope; for Codex it runs `codex mcp remove` and `codex mcp add`.
The registered command runs `sh vendor/kinetis/mcp-docs/start.sh` in an
interactive `composer:2.11` container over the install directory, so a
client session starts the server.

## Updates

`start.sh` runs from the installed package on every spawn, whether or
not the session reads a page. It takes the same `.update.lock` and reads
`.last-update-check`. When more than 86,400 seconds have passed, it runs
`composer update kinetis/mcp-docs --with-all-dependencies`, which stays
within `^1.0`, and records the time only when the update succeeded. A
spawn inside the window starts immediately; a failed update (no
network, say) starts the installed server anyway, and the next spawn
retries rather than waiting out the window.

A spawn that finds the lock held waits for it, so it starts from a
finished vendor tree and sees the timestamp the other process wrote. A
session spawned while setup runs waits for the install, and the first
spawn after it starts without a check of its own. The lock is an open
file descriptor, which the kernel releases if its holder dies, and
`start.sh` closes it before starting the server, so a long session never
holds off the next update. Composer's output goes to stderr, because
stdout carries protocol frames. An update replaces `start.sh` too, since
it runs from `vendor/`.

## Protocol

The server speaks MCP `2026-07-28` and `2025-06-18` over
`kinetis/mcp-protocol`; {doc}`appendix-mcp`'s "Protocol revisions" and
"Stdio framing" are the wire contract, shared with the application MCP
server; {doc}`mcp`'s "Protocol revisions" explains how each message's
revision is chosen. The legacy `initialize` result declares empty `tools`
and `resources` capabilities (no `listChanged` and no `subscribe`) names the server
`kinetis-mcp-docs` at the version Composer records for the installed
`kinetis/mcp-docs` package, and carries `instructions`
telling the agent to read these pages rather than answer from memory,
naming `kinetis://docs/agent-workflow` as the starting page, pointing at
`kinetis_read_doc` as the way to read one, at `kinetis_search_doc` to
locate a named term in a known page, and at `resources/read` for a whole
page, and warning that a served page can describe behavior newer
than the client's installed release. No method depends on an earlier
`initialize`.

| Method | Behavior |
|---|---|
| `initialize` | Legacy era only. Selects `2025-06-18` and declares the `tools` and `resources` capabilities. |
| `notifications/initialized` | Accepted and answered with nothing, as every notification is. |
| `ping` | An empty result. |
| `tools/list` | The two tools, `kinetis_read_doc` then `kinetis_search_doc`, with their schemas and annotations. No cursor is ever issued, and a request carrying `cursor` is `-32602`. |
| `tools/call` | Runs `kinetis_read_doc` or `kinetis_search_doc`; see "The page window" and "The page search" below. The result carries the JSON document as one text content block and the same document as `structuredContent`. An unknown tool name is `-32602`. |
| `resources/list` | The whole catalogue in one response, each entry with `uri`, `name`, `description` and `mimeType` `text/markdown`. No cursor is ever issued, and a request carrying `cursor` is `-32602`. |
| `resources/read` | Requires a non-empty string `uri`, and returns one `contents` entry with that `uri`, `mimeType` `text/markdown` and the page's markdown as `text`. |

There are two tools and no prompts or subscriptions.

### Errors

| Code | Answered when |
|---|---|
| `-32700` | The line is not valid JSON. |
| `-32600` | The JSON is not an object (a top-level array, a batch included), or `jsonrpc` is not `"2.0"`, `method` is missing or empty, or `id` is not a string or an integer. |
| `-32601` | The method is not in the table, including `notifications/initialized` sent with an `id`. |
| `-32602` | `params` is present and not an object (an array, a scalar or `null`), or `initialize` lacks a valid `protocolVersion`, `capabilities` or `clientInfo`, `resources/read` lacks `uri`, `tools/call` names an unknown tool or arguments outside that tool's schema, or a list request carries `cursor`. |
| `-32002` | Legacy era only: `resources/read` names a URI outside the catalogue; `error.data.uri` carries it. No fetch is made. The modern era answers `-32602`. |
| `-32603` | The page could not be served or is not valid UTF-8. The message is `Could not read "<uri>": ` followed by the URL and the reason (GitHub's `Retry-After` included when it sent one) and the same goes to stderr. |

A window or a search the tool ran and refused is not an error code: it
is an ordinary result carrying `isError: true` and the document
described below, so the reason stays readable.

A parse error, a batch and an unreadable `id` answer under `id: null`;
any other error answers under the request's own `id`.

A notification (a valid envelope with no `id`) is never answered and
never dispatched, whatever its method or `params` shape: JSON-RPC 2.0
gives its sender no response to read, and a frame matching no outstanding
request can desynchronize a strict client. A message that fails the
envelope check is not a notification, and still answers with `-32600` or
`-32700` even without an `id`. A well-formed client *response* message is
ignored rather than answered: this server sends no requests.

## Stdio framing

Framing belongs to `kinetis/mcp-protocol` and is described once in
{doc}`appendix-mcp`'s "Stdio framing": bounded reads, a 2 MiB payload cap,
only `\r`/`\n` stripped, and every frame written whole. A write that
makes no progress ends this binary with exit code `1` and a message on
stderr rather than leaving a truncated frame. End of input ends the loop
and the process exits `0`. Nothing but JSON-RPC frames reaches stdout.

## The page window

`kinetis_read_doc` returns one bounded line window of one catalogue
page, which is how a page is read; `resources/read` returns the whole
page, for when that is what is needed. It is annotated read-only,
non-destructive, idempotent and open-world: it changes nothing, and it
reaches the documentation origin on every call.

Its schema is closed (`additionalProperties: false`) and admits three
members:

| Argument | Contract |
|---|---|
| `uri` | Required, a non-empty string naming a catalogue page. |
| `startLine` | Optional integer from 1, default 1. The first line returned, counting from 1. |
| `lineCount` | Optional integer from 1 to 200, default 200. The most lines returned. |

A missing, misspelled, mistyped or out-of-range argument is `-32602`,
decided before any page is fetched. The server validates the whole
schema itself rather than relying on the client having done so.

A success is one JSON text document:

```{code-block} json
{
    "status": "ok",
    "uri": "kinetis://docs/appendix-routing-validation",
    "ref": "framework/v1.5.3",
    "warnings": [],
    "startLine": 1,
    "endLine": 118,
    "hasMore": true,
    "content": "# Appendix: Routing & Validation\n..."
}
```

`ref` is the Git ref the page was served from and `warnings` lists
every fallback taken; see [Release pinning](#release-pinning).
`endLine` is the last line the response actually carries, and `hasMore`
says whether the page continues past it. Both describe that one
response. A caller reads on by repeating the call with `startLine` set
to `endLine + 1`; there is no cursor, token or byte offset, and none is
needed, because the line numbers are the page's own.

The page is split after every newline, so each line carries its own
terminator: CRLF survives, a blank line is a line, and a page whose
last line has no newline keeps it that way. Concatenating successive
windows of one page therefore reproduces it byte for byte, as long as
every window reports the same `ref` and that ref's content did not
change between the calls; a release tag never changes.

Two bounds end a window, whichever comes first: `lineCount` lines, and
32,768 bytes of `content`. A line that would carry the response past
the byte ceiling ends the window before it rather than being split, so
`endLine` can fall short of the lines asked for: some pages carry
single lines of several kilobytes, which is why a line count alone does
not bound a response. The first line of a window is always returned,
whatever its size: a window carrying nothing would leave a caller no
line to continue from, so a single line longer than the ceiling is
served whole, and that is the only case a response exceeds it.

A refusal is the same shape, carrying a stable code and nothing else:

| Code | Refused when |
|---|---|
| `resource_unknown` | `uri` is well-formed but names no catalogue page. No fetch is made. |
| `line_out_of_range` | `startLine` is past the last line of the page. |

Every call reads the page again, through the cache described under
[Page fetch](#page-fetch). Two windows of a page served from `main` can
come from two different states of it, and `hasMore` is only ever a
statement about the response carrying it. A fetch or UTF-8 failure
answers `-32603` exactly as a resource read does.

## The page search

`kinetis_search_doc` reports the lines of one catalogue page that
contain a literal string, so a named term in a known page is located
with one call and then read with a window around it. It carries the
window's annotations and reaches the documentation origin the same way.

Its schema is closed and admits three members:

| Argument | Contract |
|---|---|
| `uri` | Required, a non-empty string naming a catalogue page. |
| `query` | Required string of 1 to 256 characters, counted in Unicode code points as JSON Schema's `maxLength` counts them. |
| `startLine` | Optional integer from 1, default 1. The first line scanned. |

A missing, misspelled, mistyped or out-of-range argument (the window's
`lineCount` included) is `-32602`, decided before any page is fetched.

A success is one JSON text document:

```{code-block} json
{
    "status": "ok",
    "uri": "kinetis://docs/appendix-database",
    "ref": "database-bridge/v1.8.0",
    "warnings": [],
    "query": "DB_REPORTING_DRIVER",
    "startLine": 1,
    "matches": [
        {
            "line": 133,
            "content": "DB_REPORTING_DRIVER=auto"
        }
    ],
    "hasMore": false
}
```

Matching is literal and case-sensitive, with no pattern syntax. Line
numbers are the ones a window reports, and each line is compared
without its terminator, `\n` or `\r\n`, so a match's `content` is the
line without it and a query containing a line break matches nothing.

A response carries at most 50 matches. `hasMore` says a later line
matches too; continue with `startLine` set to the last reported `line`
plus one. No match is a success with an empty `matches`. A match
carries its whole line, so a response is bounded by the 50 matches and
the fetch's own size cap.

The refusals are the window's own, `resource_unknown` and
`line_out_of_range`, under the same conditions. `ref` and `warnings`
are the window's own, and a fetch or UTF-8 failure answers `-32603`
exactly as a resource read does.

## Release pinning

Two sources are read, each a GitHub repository's `docs/` directory:

| URI prefix | Repository | Catalogue owner |
|---|---|---|
| `kinetis://docs/` | `kinetis-dev/kinetis` | `kinetis/framework` |
| `kinetis://vector/` | `kinetis-dev/vector-dev` | `kinetis/vector` |

Each catalogue entry names a `package`, and the page is read at that
package's release tag: `<name without vendor>/v<X.Y.Z>`, from the
version `Composer\InstalledVersions` reports; `kinetis/queue` 1.4.2 is
read at `queue/v1.4.2`. The release pipeline creates that tag on the
monorepo commit each package release was split from. The page is read
from `main` instead, with the reason in `warnings`, when the package is
not installed, when its version is not a stable `X.Y.Z` (a branch, a
pre-release), or when the tag does not carry the page (404).

The standalone server runs from its own install directory, so it sees
the packages installed there, not a project's, and serves `main` with a
warning. {doc}`orbitron` reads the project's own inventory on every
call, so a page follows a completed `composer require` or `update`
without a restart.

## Page fetch

A page at a ref is requested from
`https://raw.githubusercontent.com/<repository>/refs/tags/<tag>/docs/<path>`,
or `refs/heads/main` for `main`. The repositories are constants and the
path comes from the catalogue; no message chooses the origin, the ref or
the path.

- TLS verifies the peer and the host name, at TLS 1.2 or later.
- Redirects are not followed.
- A 10-second idle timeout and a 30-second total deadline bound the
  request.
- The body is streamed and abandoned once it passes 4 MiB, rather than
  accumulated, and a body that is not UTF-8 is refused.

Fetched files are kept on disk, one file per URL, written to a temporary
file and renamed into place so a reader never sees a partial copy. The
standalone server uses `$XDG_CACHE_HOME/kinetis/mcp-docs`, or
`~/.cache/kinetis/mcp-docs` when that is unset; Orbitron uses the
project's `.kinetis-cache/docs/`.

- A release-tag copy is final: its content never changes, so it is
  never requested again.
- A `main` copy is served for ten minutes, then requested again.
- When GitHub answers `429` or a `5xx`, or cannot be reached, a cached
  copy is served however old it is, with a note in `warnings`.
- Without a copy, a `429` or `5xx` fails with GitHub's `Retry-After`;
  `404` on `main`, any other status, and a transport failure fail with
  their own reason.

No GitHub token is read or sent.

## The catalogue

Each source publishes its page list as `docs/_extra/catalogue.json`:

```{code-block} json
{
    "version": 1,
    "pages": [
        {
            "path": "queue.md",
            "title": "Queue",
            "description": "kinetis/queue: a backend-agnostic background job queue",
            "package": "kinetis/queue"
        }
    ]
}
```

`path` is relative to `docs/`, and the resource URI is the source's
prefix followed by the path without `.md`. The catalogue is read at the
release of the source's owner package, with the same fallback to `main`
as a page, and the listing is reused for ten minutes. A source whose
catalogue cannot be read contributes no pages, and an entry without that
shape is skipped; both are reported on stderr. In the monorepo,
`tools/validate-docs-catalogue.php` holds the catalogue to every
`docs/*.md` page and to the manifest's packages on every change, and the
documentation build publishes it at `https://kinetis.dev/docs/catalogue.json`.

## See also

- {doc}`mcp-docs`: setup and use.
- {doc}`orbitron`: the harness that composes this package to serve the
  same resources from one project-local connection.
- {doc}`appendix-packages`: `Kinetis\McpDocs` in the package map.
