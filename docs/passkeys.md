# Passkeys

````{note}
Not part of core. Install it separately:

```{code-block} sh
composer require kinetis/passkeys
```
````

Passkey (WebAuthn) registration and sign-in for browser applications,
over [web-auth/webauthn-lib](https://github.com/web-auth/webauthn-lib).
A passkey signs the user into the cookie session from {doc}`session`
with `Session::signIn()`. The package ships the ceremonies and a SQL
store; the routes and pages are yours.

## Requirements

- `kinetis/session` with a `SESSION_DRIVER`, and a
  `SessionUserProviderInterface` binding so `SessionAuthMiddleware` can
  turn the sign-in into a current user; see
  [Sign in](session.md#sign-in).
- A MySQL or PostgreSQL connection through `kinetis/database-bridge`
  ({doc}`persistence`) for the `kinetis_passkeys` table.
- A browser library for the client half. The examples use
  [`@simplewebauthn/browser`](https://simplewebauthn.dev/docs/packages/browser)
  v14.

## Configure

```{code-block} text
:caption: .env
PASSKEY_RP_ID=example.com
PASSKEY_RP_NAME="Example"
PASSKEY_ORIGINS=https://example.com,https://app.example.com
```

| Key | Default | Purpose |
|---|---|---|
| `PASSKEY_RP_ID` | *(unset: package inert)* | The relying party ID: the registrable domain the passkeys belong to, as a lowercase host name with no scheme or port. |
| `PASSKEY_RP_NAME` | the RP ID | The name a browser may show while creating a passkey. |
| `PASSKEY_ORIGINS` | *(required with an RP ID)* | Comma-separated exact origins the ceremonies run on. |
| `PASSKEY_CHALLENGE_TTL` | `300` | Seconds an options response can be answered. |
| `PASSKEY_DB_CONNECTION` | `default` | The connection holding `kinetis_passkeys`: the name in its `DB_<NAME>_CONNECTION` key. |

Every origin is `scheme://host[:port]` with no path, and its host is the
RP ID or a subdomain of it. Origins are `https`. The one exception is
local development: with `PASSKEY_RP_ID=localhost`, an
`http://localhost:<port>` origin is accepted, because browsers treat
localhost as a secure context.

```{code-block} text
:caption: .env (development)
PASSKEY_RP_ID=localhost
PASSKEY_ORIGINS=http://localhost:8000
```

The settings are validated at boot: a malformed RP ID, an origin outside
these rules, a TTL that is not a positive integer, or a named connection
nothing binds fails before the first request. Without `PASSKEY_RP_ID`
the package binds nothing.

A passkey belongs to its RP ID for good. Changing `PASSKEY_RP_ID` later
makes every registered passkey unusable, so choose the domain the
application will keep: a passkey for `example.com` works on
`app.example.com` when that origin is listed, but not the other way
round.

## Create the table

Copy the stub for your connection's dialect into `migrations/` (or
`migrations/<name>/` for a named `PASSKEY_DB_CONNECTION`) and run it, as
{ref}`migrations-package-tables` describes:

```{code-block} sh
cp vendor/kinetis/passkeys/resources/migrations/create_kinetis_passkeys_table.mysql.php.stub \
   migrations/$(date +%Y%m%d%H%M%S)_create_kinetis_passkeys_table.php
vendor/bin/kinetis migrate
```

One row per passkey: its key `id` (the hex SHA-256 of the credential ID,
which can be up to 1,023 bytes), the base64url `credential_id`, the
`user_id`, the `user_handle`, the library's credential `record` as JSON,
the `name`, and `created_at` and `last_used_at` as Unix seconds.

## Register a passkey

Registration adds a passkey to a signed-in user. A sign-up flow creates
the user, calls `Session::signIn()`, then registers. The user class here
is your own `CurrentUserInterface` implementation, the one your
`SessionUserProviderInterface` returns:

```{code-block} php
use Kinetis\Http\Attributes\Body;
use Kinetis\Http\Attributes\Delete;
use Kinetis\Http\Attributes\Get;
use Kinetis\Http\Attributes\Middleware;
use Kinetis\Http\Attributes\Patch;
use Kinetis\Http\Attributes\Post;
use Kinetis\Http\Attributes\Query;
use Kinetis\Http\CurrentUserInterface;
use Kinetis\Http\Responses\ErrorResponse;
use Kinetis\Http\Responses\JsonResponse;
use Kinetis\Passkeys\Passkey;
use Kinetis\Passkeys\PasskeyCeremonies;
use Kinetis\Passkeys\PasskeyStoreInterface;
use Kinetis\Session\Middleware\CsrfMiddleware;
use Kinetis\Session\Middleware\SessionAuthMiddleware;
use Kinetis\Session\Middleware\SessionMiddleware;
use Kinetis\Session\Session;
use Kinetis\Validation\Constraints\MaxLength;
use Kinetis\Validation\Constraints\NotBlank;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class User implements CurrentUserInterface
{
    public function __construct(
        public int $id,
        public string $email,
        public string $name,
    ) {}

    public function id(): int
    {
        return $this->id;
    }
}

final readonly class RenamePasskey
{
    public function __construct(
        #[NotBlank]
        #[MaxLength(255)]
        public string $name,
    ) {}
}

#[Middleware(SessionMiddleware::class)]
#[Middleware(SessionAuthMiddleware::class)]
#[Middleware(CsrfMiddleware::class)]
final readonly class PasskeyController
{
    public function __construct(
        private PasskeyCeremonies $passkeys,
        private PasskeyStoreInterface $store,
        private Session $session,
        private CurrentUserInterface $user,
    ) {}

    #[Post('/passkeys/options')]
    public function options(): array
    {
        \assert($this->user instanceof User);

        return $this->passkeys->registrationOptions($this->session, $this->user->id, $this->user->email, $this->user->name);
    }

    #[Post('/passkeys')]
    public function register(
        ServerRequestInterface $request,
        #[Query] #[NotBlank] #[MaxLength(255)] string $name,
    ): ResponseInterface {
        $passkey = $this->passkeys->register($this->session, $this->user->id(), (string) $request->getBody(), $name);

        return $passkey === null
            ? ErrorResponse::create(400, 'Passkey not registered.')
            : JsonResponse::create(self::view($passkey), 201);
    }

    #[Get('/passkeys')]
    public function list(): array
    {
        return \array_map(self::view(...), $this->store->forUser($this->user->id()));
    }

    #[Patch('/passkeys/{id}')]
    public function rename(string $id, #[Body] RenamePasskey $body): ResponseInterface
    {
        return $this->store->rename($this->user->id(), $id, $body->name)
            ? JsonResponse::create(['renamed' => true])
            : ErrorResponse::create(404, 'No such passkey.');
    }

    #[Delete('/passkeys/{id}')]
    public function delete(string $id): ResponseInterface
    {
        $signedInAt = $this->session->authenticatedAt();

        if ($signedInAt === null || \time() - $signedInAt > 300) {
            return ErrorResponse::create(403, 'Sign in again to remove a passkey.');
        }

        return $this->store->delete($this->user->id(), $id)
            ? JsonResponse::create(['deleted' => true])
            : ErrorResponse::create(404, 'No such passkey.');
    }

    /** @return array{id: string, name: string, createdAt: int, lastUsedAt: ?int} */
    private static function view(Passkey $passkey): array
    {
        return [
            'id' => $passkey->id,
            'name' => $passkey->name,
            'createdAt' => $passkey->createdAt,
            'lastUsedAt' => $passkey->lastUsedAt,
        ];
    }
}
```

`registrationOptions()` returns the options JSON for
`startRegistration()` and keeps the options in the session.
`register()` takes the browser's response, as JSON text or decoded,
verifies it against those options, and stores the passkey under the
name. The user's first passkey gets a random 32-byte user handle and
later ones reuse it, and passkeys the user already has are listed in
`excludeCredentials`, so the browser refuses to register one
authenticator twice.

The delete route asks for a sign-in from the last five minutes: someone
holding an unlocked browser should not be able to remove the user's
passkeys. The user signs in with a passkey again, which renews
`authenticatedAt()`. Removing the last passkey of an account that has no
other way to sign in locks it out, so check `forUser()` first if your
application allows that.

`rename()` and `delete()` act only on a passkey of the user they are
given, and report `false` for any other id. `rename()` throws
`InvalidArgumentException` for a name that is empty or longer than 255
characters, which the `RenamePasskey` constraints reject first.

## Sign in

```{code-block} php
use Kinetis\Http\Attributes\Get;
use Kinetis\Http\Attributes\Middleware;
use Kinetis\Http\Attributes\Post;
use Kinetis\Http\Responses\ErrorResponse;
use Kinetis\Http\Responses\JsonResponse;
use Kinetis\Passkeys\PasskeyCeremonies;
use Kinetis\Session\Middleware\SessionMiddleware;
use Kinetis\Session\Session;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

#[Middleware(SessionMiddleware::class)]
#[Middleware(PasskeyRateLimitMiddleware::class)]
final readonly class PasskeyLoginController
{
    public function __construct(
        private PasskeyCeremonies $passkeys,
        private Session $session,
    ) {}

    #[Get('/passkeys/login/options')]
    public function options(): array
    {
        return $this->passkeys->loginOptions($this->session);
    }

    #[Post('/passkeys/login')]
    public function login(ServerRequestInterface $request): ResponseInterface
    {
        $userId = $this->passkeys->login($this->session, (string) $request->getBody());

        return $userId === null
            ? ErrorResponse::create(401, 'Passkey not accepted.')
            : JsonResponse::create(['signedIn' => true]);
    }
}
```

`loginOptions()` names no credentials: the browser offers every passkey
it holds for the RP ID, and the one the user picks carries its own user
handle. `login()` finds the passkey by credential ID, checks that the
response's user handle is the one stored with it, verifies the
assertion, stores the new signature counter, backup flags and
`last_used_at`, and calls `Session::signIn()` with the passkey's user
ID. `SqlPasskeyStore` keeps `user_id` as text and returns a canonical
decimal one (`42`, not `042`) as an integer, so an integer ID signs in
as the integer it was registered with.

These routes need no CSRF token. A response only verifies against the
challenge in the same session, and a cross-site page cannot read the
options response to learn it, as long as the options route answers no
cross-origin reads (no permissive CORS on it).

## In the browser

```{code-block} javascript
import { startAuthentication, startRegistration } from '@simplewebauthn/browser';

const csrfToken = document.querySelector('meta[name="csrf-token"]').content;

export async function addPasskey(name) {
  const optionsJSON = await (await fetch('/passkeys/options', {
    method: 'POST',
    headers: { 'X-CSRF-Token': csrfToken },
  })).json();
  const credential = await startRegistration({ optionsJSON });

  const response = await fetch('/passkeys?name=' + encodeURIComponent(name), {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
    body: JSON.stringify(credential),
  });

  if (!response.ok) {
    throw new Error('The passkey was not registered.');
  }
}

export async function signInWithPasskey() {
  const optionsJSON = await (await fetch('/passkeys/login/options')).json();
  const credential = await startAuthentication({ optionsJSON });

  const response = await fetch('/passkeys/login', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(credential),
  });

  if (response.ok) {
    // signIn() replaced the CSRF token: load a page that renders the new one.
    window.location.assign('/dashboard');
  }
}

export async function renamePasskey(id, name) {
  await fetch('/passkeys/' + encodeURIComponent(id), {
    method: 'PATCH',
    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
    body: JSON.stringify({ name }),
  });
}

export async function removePasskey(id) {
  const response = await fetch('/passkeys/' + encodeURIComponent(id), {
    method: 'DELETE',
    headers: { 'X-CSRF-Token': csrfToken },
  });

  if (response.status === 403) {
    throw new Error('Sign in again with a passkey, then remove it.');
  }
}
```

The page renders `Session::csrfToken()` into the `csrf-token` meta tag;
see [CSRF from JavaScript](session.md#csrf-from-javascript).
`startRegistration()` and `startAuthentication()` throw when the user
cancels or no passkey is available; `@simplewebauthn/browser` documents
the errors.

## Limit the request rate

The options and sign-in routes are public. A subclass of
`RateLimitMiddleware` ({doc}`middleware`) bounds how often one client can
call them; `PasskeyLoginController` above declares it on the whole
controller:

```{code-block} php
use Kinetis\Http\Middleware\RateLimitMiddleware;
use Psr\SimpleCache\CacheInterface;

final class PasskeyRateLimitMiddleware extends RateLimitMiddleware
{
    public function __construct(CacheInterface $cache)
    {
        parent::__construct($cache, 'passkeys', maxAttempts: 10, windowSeconds: 60);
    }
}
```

The limiter needs a cache that counts atomically: Redis through
`kinetis/cache-redis` ({doc}`redis`).

## Send a browser to the sign-in page

`SessionAuthMiddleware` answers `401` for every request without a
sign-in. A page the user navigated to should send them to the sign-in
page instead, while `fetch()` calls keep the `401`. Browsers send
`Sec-Fetch-Mode: navigate` only on navigations:

```{code-block} php
use Kinetis\Container\RequestScope;
use Kinetis\Http\CurrentUserInterface;
use Kinetis\Http\Responses\RedirectResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final readonly class RedirectGuestsToSignIn implements MiddlewareInterface
{
    public function __construct(private RequestScope $scope) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = $handler->handle($request);

        // No current user means the 401 came from SessionAuthMiddleware,
        // not from the handler.
        if (
            $response->getStatusCode() === 401
            && $request->getHeaderLine('Sec-Fetch-Mode') === 'navigate'
            && !$this->scope->isRegistered(CurrentUserInterface::class)
        ) {
            return RedirectResponse::to('/sign-in', 303);
        }

        return $response;
    }
}
```

Declare it between the two session middlewares:

```{code-block} php
#[Middleware(SessionMiddleware::class)]
#[Middleware(RedirectGuestsToSignIn::class)]
#[Middleware(SessionAuthMiddleware::class)]
final readonly class DashboardController { /* ... */ }
```

## Security model

- **User verification is required.** The authenticator confirms the
  user with a biometric or a PIN on every ceremony, and a response
  without the UV flag is refused. A passkey is then possession and
  verification at once, so it stands alone as a sign-in; without UV,
  anyone holding the unlocked device could use it.
- **The passkey must be discoverable.** Registration requires a resident
  key and sign-in sends no credential list, so the user signs in without
  typing a user name, and the server never reveals which accounts have
  passkeys. The user handle stored on the authenticator is 32 random
  bytes, not the user ID or an email address.
- **Challenges are single use.** Options are stored in the session with
  the time they were made. `register()` and `login()` remove them before
  checking anything, so a failed attempt spends them too, and they
  refuse options older than `PASSKEY_CHALLENGE_TTL`. The removal
  persists when the route returns a response, as the routes above do.
- **The RP ID and origins are exact.** The authenticator signs a hash of
  the RP ID and the browser reports the page's origin; both must match
  the configuration, and subdomains are not admitted unless listed.
- **Clones and changed authenticators are refused.** A signature counter
  that does not advance, where the authenticator keeps one, and a
  backup-eligibility flag that differs from the one recorded at
  registration both reject the sign-in.
- **Attestation is `none`.** The server asks for no statement of the
  authenticator's make and model, and checks none: any authenticator
  that performs user verification is accepted.
- **Signing in rotates the session.** `signIn()` regenerates the session
  id and CSRF token, so nothing fixed before sign-in carries over.

## Rejections

`register()` and `login()` return `null` for every rejection and throw
for none caused by the client: malformed JSON, a response for the wrong
ceremony, an unknown credential, a failed check, a duplicate
credential, or options made for another user. Each rejection writes one
`debug` line through the application's logger, naming the ceremony and
the reason, with no credential ID, signature or key. Raise the log level
to `debug` while you set up a new origin to see why a browser's response
is refused. Failures of the database itself still throw.

## Configuring

The package reads the `PASSKEY_*` keys once, when it registers at boot,
and binds `PasskeySettings`, a `SqlPasskeyStore` on the
`PASSKEY_DB_CONNECTION` link, built at boot, and one `PasskeyCeremonies`
for the process. To keep passkeys elsewhere, bind your own
`PasskeyStoreInterface` in `bootstrap.php`; the ceremonies use it.

## See also

- {doc}`session`: the session, `signIn()` and `SessionAuthMiddleware`.
- {doc}`auth`: bearer tokens for API clients.
- {doc}`migrations`: running the table migration.
- {doc}`middleware`: rate limiting and route middleware order.
