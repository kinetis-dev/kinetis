<p align="center">
  <img src="logo.svg" alt="Kinetis" width="420">
</p>

<p align="center">
  <strong>kinetis/session</strong>
  <br>
  <strong>Cookie-backed sessions and CSRF protection for Kinetis</strong>
</p>

<p align="center">
  <a href="https://packagist.org/packages/kinetis/session"><img src="https://img.shields.io/packagist/v/kinetis/session?label=version" alt="Packagist Version"></a>
  <a href="https://packagist.org/packages/kinetis/session"><img src="https://img.shields.io/packagist/dt/kinetis/session" alt="Packagist Downloads"></a>
  <a href="https://packagist.org/packages/kinetis/session"><img src="https://img.shields.io/packagist/php-v/kinetis/session" alt="PHP Version"></a>
  <a href="https://packagist.org/packages/kinetis/session"><img src="https://img.shields.io/packagist/l/kinetis/session" alt="License"></a>
  <a href="https://github.com/kinetis-dev/kinetis/actions/workflows/ci.yml"><img src="https://github.com/kinetis-dev/kinetis/actions/workflows/ci.yml/badge.svg" alt="CI"></a>
</p>

---

Part of [Kinetis](https://kinetis.dev/), a non-blocking PHP framework for
API-first applications, developed in the
[kinetis-dev/kinetis](https://github.com/kinetis-dev/kinetis) monorepo.

The browser-application counterpart to the token-based [`kinetis/auth`](https://github.com/kinetis-dev/auth)
and [`kinetis/auth-jwt`](https://github.com/kinetis-dev/auth-jwt) packages: one store interface, three storage
drivers, and two route middlewares.

```php
use Kinetis\Http\Attributes\Middleware;
use Kinetis\Session\Middleware\CsrfMiddleware;
use Kinetis\Session\Middleware\SessionMiddleware;
use Kinetis\Session\Session;

#[Middleware(SessionMiddleware::class)]
#[Middleware(CsrfMiddleware::class)]
final readonly class PreferencesController
{
    public function __construct(private Session $session) {}
}
```

Sessions load lazily and persist only when written: a route that never
touches its session performs no storage round trip and sends no cookie.
Session values are JSON-serializable application data: every store
projects the session to JSON, and a read decodes it back to plain
arrays and scalars. Concurrent updates of one live session are
last-write-wins by design (no session locking to serialize a browser's
parallel requests), and removing a stored id is terminal: a request
writing back the unchanged id it read has that write refused, and sends
no cookie, once a logout or rotation has removed it, so a stale write
cannot recreate a retired id. A concurrent request that calls
`regenerate()` itself writes under a new id and is not coordinated with
that logout.

A cookie id that is wellformed but unknown to the store (fabricated,
or expired) is never trusted as-is: the first real access rotates it
to a fresh id before anything can be exposed or written under it, and
that rotation persists nothing until something needs a stable identity,
so checking a CSRF token can never be what allocates a session.
`Session::regenerate()` is the complementary session-fixation defense
for a *known*, previously-issued id; call it on login. It rotates the
CSRF token with the id, keeping every application key, so a form
rendered before the privilege change needs re-rendering with the new
token. Full rules:
[kinetis.dev/docs/session.html](https://kinetis.dev/docs/session.html).

## Provides

Installing this package auto-registers, via `extra.kinetis`:

- **A container binding** for `SessionStoreInterface`, driven by
  `SESSION_DRIVER`: `file` (one JSON file per session, suited to
  development), `redis` (the `CacheInterface` binding Kinetis already
  builds from your Redis configuration, so one client serves the whole
  application; needs [`kinetis/cache-redis`](https://github.com/kinetis-dev/cache-redis) and `REDIS_URL`,
  `REDIS_HOST`, or `REDIS_CLUSTER` with `REDIS_CLUSTER_SEEDS`), or `sql`
  (a `kinetis_sessions` table over the persistence contracts, on the
  `db.<name>` link
  [`kinetis/database-bridge`](https://github.com/kinetis-dev/database-bridge)
  binds for the connection `SESSION_DB_CONNECTION` names, or one your own
  `bootstrap.php` binds, built at boot so the connection never first
  opens inside a request; migration stubs shipped in
  `resources/migrations/`). Unset means the package binds nothing.
- **One command** on `vendor/bin/kinetis`: `session:gc`, deleting
  expired sessions from the bound store; schedule it with cron or an
  equivalent for the `file` and `sql` drivers. The `redis` driver needs
  no collection: the key's own TTL expires it.

Nothing else. The three middlewares are explicit opt-ins attached per
route or controller: `SessionMiddleware` registers the request's
`Session` on the request scope, `CsrfMiddleware` (stacked after it)
enforces a synchronizer token on state-changing methods via
`X-CSRF-Token` or a form's `_token` field, with `hash_equals()`
comparison, and `SessionAuthMiddleware` (also after it) registers the
signed-in user as `CurrentUserInterface`.

## Sign-in

`Session::signIn($userId)` regenerates the session and records the user;
`userId()` and `authenticatedAt()` read it back, and `destroy()` signs
out. Bind a `SessionUserProviderInterface` and declare
`SessionAuthMiddleware` after `SessionMiddleware` on a guarded route: it
answers `401` when nobody is signed in, and signs out a session whose
user is gone or whose sign-in is older than `SESSION_AUTH_LIFETIME`.
[`kinetis/passkeys`](https://github.com/kinetis-dev/passkeys) signs a
session in with a passkey.

## Configuration

| Key | Default | Purpose |
|---|---|---|
| `SESSION_DRIVER` | none | `file`, `redis`, or `sql`; unset = inert. |
| `SESSION_LIFETIME` | `7200` | Seconds a session stays readable from its last write; the cookie's `Max-Age` and the store's own TTL always refresh together. |
| `SESSION_COOKIE` | `kinetis_session` | Cookie name. A `__Host-`/`__Secure-` prefix requires `SESSION_SECURE`. |
| `SESSION_SAMESITE` | `Lax` | Cookie `SameSite` attribute: `Strict`, `Lax`, or `None`, any casing. `None` requires `SESSION_SECURE`. |
| `SESSION_SECURE` | `true` | Cookie `Secure` attribute; `false` only for non-TLS local dev. |
| `SESSION_FILES_DIR` | system temp | The `file` driver's directory. |
| `SESSION_DB_CONNECTION` | `default` | The `sql` driver's connection, the name in its `DB_<NAME>_CONNECTION` key. |
| `SESSION_AUTH_LIFETIME` | `43200` | Seconds a sign-in stays valid, read by `SessionAuthMiddleware`. |

## Installation

```sh
composer require kinetis/session
```

Requires PHP 8.5 or 8.6 and [`kinetis/framework`](https://github.com/kinetis-dev/framework).
Full documentation:
[kinetis.dev/docs/session.html](https://kinetis.dev/docs/session.html).

## License

MIT. See [LICENSE](LICENSE).
