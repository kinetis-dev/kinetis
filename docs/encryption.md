# Encryption

````{note}
Not part of core. Install it separately:

```{code-block} sh
composer require kinetis/encryption
```
````

Authenticated encryption for strings: a third-party token stored in the
database, or opaque state handed to a client in a cookie. Values are
sealed with XChaCha20-Poly1305 through `ext-sodium`, and each one is
bound to a purpose. The key rotates without invalidating values made
under the previous one.

## Generate a key

```{code-block} sh
php vendor/bin/kinetis encryption:key
```

The command prints one `ENCRYPTION_KEY=` line and writes nothing. Put
the line in the environment the same way as any other secret. A key is
32 random bytes in base64url without padding: 43 characters, the form
the command prints.
The command runs without the application bootstrap, so it works while
the configured key is missing or malformed.

With `ENCRYPTION_KEY` set, the package binds one `Encrypter` for the
process at boot. A key that is not base64url without padding, or does
not encode exactly 32 bytes, fails the boot with an error naming the
variable; the message never contains the value. Without
`ENCRYPTION_KEY` nothing is bound, and a class that injects `Encrypter`
fails when it is resolved.

## Encrypt and decrypt

```{code-block} php
use Kinetis\Encryption\Encrypter;

final readonly class GitHubTokens
{
    public function __construct(private Encrypter $encrypter) {}

    public function seal(string $token): string
    {
        return $this->encrypter->encrypt($token, 'token:github');
    }

    public function open(string $stored): ?string
    {
        return $this->encrypter->decrypt($stored, 'token:github');
    }
}
```

`decrypt()` returns `null` for any value it cannot open: a malformed or
truncated value, one altered by a single bit, one made for another
purpose, or one made under a key the process no longer holds. It never
throws for the value. Treat `null` as "no value": ask the user to
reconnect the account, or start the cookie state afresh.

Only strings are encrypted. JSON-encode structured data first and decode
it after a successful `decrypt()`.

## Purposes

The purpose is authenticated with the value, so a value made for one
purpose decrypts to `null` under any other. Give each use its own
purpose: `token:github` and `token:slack` for stored tokens, `'cookie:'
. $name` for a cookie. A client then cannot copy one cookie's value into
another cookie, or a stored token into a cookie, and have it accepted.

A purpose must not be empty. An empty one is a programming error, and
both methods throw `InvalidArgumentException` for it.

## An encrypted cookie

The value is `v1.` followed by base64url characters, all valid in a
cookie value without quoting. Build the `Set-Cookie` header with
`Secure`, `HttpOnly` and `SameSite`, and read the cookie from
`getCookieParams()`:

```{code-block} php
use Kinetis\Encryption\Encrypter;
use Kinetis\Http\Attributes\Body;
use Kinetis\Http\Attributes\Get;
use Kinetis\Http\Attributes\Post;
use Kinetis\Http\Responses\JsonResponse;
use Kinetis\Validation\Constraints\In;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class Filters
{
    public function __construct(
        #[In(['open', 'closed', 'all'])]
        public string $status = 'open',
        #[In(['newest', 'oldest'])]
        public string $sort = 'newest',
    ) {}
}

final readonly class FiltersController
{
    private const string COOKIE = '__Host-filters';

    public function __construct(private Encrypter $encrypter) {}

    #[Post('/filters')]
    public function save(#[Body] Filters $filters): ResponseInterface
    {
        $value = $this->encrypter->encrypt(json_encode($filters, JSON_THROW_ON_ERROR), 'cookie:' . self::COOKIE);

        return JsonResponse::create(['saved' => true])->withAddedHeader(
            'Set-Cookie',
            self::COOKIE . "={$value}; Path=/; Max-Age=2592000; Secure; HttpOnly; SameSite=Lax",
        );
    }

    #[Get('/filters')]
    public function show(ServerRequestInterface $request): array
    {
        $value = $request->getCookieParams()[self::COOKIE] ?? null;
        $json = is_string($value) ? $this->encrypter->decrypt($value, 'cookie:' . self::COOKIE) : null;

        return $json === null ? [] : json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    }
}
```

Encryption hides and authenticates the value; it does not stop a client
from sending back an older value it was once given. Keep anything that
must not be replayed on the server, in a session or the database. The
`__Host-` prefix and the attribute rules are the same as for the session
cookie; see [Cookie security](session.md#cookie-security). A browser
keeps about 4 KB per cookie; a value is 57 characters plus four thirds
of the plaintext's length.

## Rotate the key

`ENCRYPTION_PREVIOUS_KEYS` holds older keys, comma-separated, in the same
encoding. They decrypt only. `decrypt()` tries `ENCRYPTION_KEY` first,
then each previous key in order; `encrypt()` always uses
`ENCRYPTION_KEY`.

1. Generate a new key with `encryption:key`.
2. Deploy with the new key appended to `ENCRYPTION_PREVIOUS_KEYS` and the
   current key unchanged. With more than one instance, this step lets an
   instance still on the old configuration read values the new key
   makes later. A single process can skip it.
3. Deploy with the new key as `ENCRYPTION_KEY` and the old one in
   `ENCRYPTION_PREVIOUS_KEYS`:

   ```{code-block} text
   ENCRYPTION_KEY=<new key>
   ENCRYPTION_PREVIOUS_KEYS=<old key>
   ```

4. Re-encrypt each stored value: decrypt it and encrypt the result. A
   cookie made under the old key stays readable only while the old key
   is configured, so keep it at least as long as the cookie's `Max-Age`
   or accept that older cookies read as absent.
5. Remove the old key from `ENCRYPTION_PREVIOUS_KEYS`. A value still
   made under it decrypts to `null` from then on.

Keys are read once, at boot, so every change takes effect when the
workers restart. A previous-key entry that is empty or malformed fails
the boot, and so does `ENCRYPTION_PREVIOUS_KEYS` without
`ENCRYPTION_KEY`.

## Format

```{code-block} text
v1.<base64url without padding of nonce || ciphertext || tag>
```

The nonce is 24 random bytes, fresh for every call, so the same
plaintext encrypts to a different value each time. The tag is 16 bytes,
and the purpose is the associated data. The value carries no key
identifier: a decryption tries each configured key until one
authenticates the value.

## Configuring

```{code-block} text
ENCRYPTION_KEY=
ENCRYPTION_PREVIOUS_KEYS=
```

Both are read once, when the package registers `Encrypter` at boot.
Surrounding whitespace in each `ENCRYPTION_PREVIOUS_KEYS` entry is
ignored.

## See also

- {doc}`session`: server-side state and the cookie attributes.
- {doc}`config`: how the environment is read.
- {doc}`cli`: running `vendor/bin/kinetis` commands.
