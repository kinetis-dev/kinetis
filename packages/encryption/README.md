<p align="center">
  <img src="logo.svg" alt="Kinetis" width="420">
</p>

<p align="center">
  <strong>kinetis/encryption</strong>
  <br>
  <strong>Authenticated string encryption for Kinetis, with key rotation</strong>
</p>

<p align="center">
  <a href="https://packagist.org/packages/kinetis/encryption"><img src="https://img.shields.io/packagist/v/kinetis/encryption?label=version" alt="Packagist Version"></a>
  <a href="https://packagist.org/packages/kinetis/encryption"><img src="https://img.shields.io/packagist/dt/kinetis/encryption" alt="Packagist Downloads"></a>
  <a href="https://packagist.org/packages/kinetis/encryption"><img src="https://img.shields.io/packagist/php-v/kinetis/encryption" alt="PHP Version"></a>
  <a href="https://packagist.org/packages/kinetis/encryption"><img src="https://img.shields.io/packagist/l/kinetis/encryption" alt="License"></a>
  <a href="https://github.com/kinetis-dev/kinetis/actions/workflows/ci.yml"><img src="https://github.com/kinetis-dev/kinetis/actions/workflows/ci.yml/badge.svg" alt="CI"></a>
</p>

---

Part of [Kinetis](https://kinetis.dev/), a non-blocking PHP framework for
API-first applications, developed in the
[kinetis-dev/kinetis](https://github.com/kinetis-dev/kinetis) monorepo.

`Encrypter` seals strings with XChaCha20-Poly1305 through `ext-sodium`.
Each value is bound to a purpose, so a value made for one use never
decrypts as another. `decrypt()` returns `null` for any value it cannot
authenticate and never throws for it.

```php
use Kinetis\Encryption\Encrypter;

$sealed = $encrypter->encrypt($token, 'token:github');
$token = $encrypter->decrypt($sealed, 'token:github'); // null when not authentic
```

Strings only: JSON-encode structured data first.

## Configuration

| Key | Default | Purpose |
| --- | --- | --- |
| `ENCRYPTION_KEY` | *(unset: no encrypter)* | 32 bytes in base64url without padding. Encrypts and decrypts. |
| `ENCRYPTION_PREVIOUS_KEYS` | | Older keys, comma-separated. Decrypt only, so the key rotates without invalidating stored values. |

Generate a key with `php vendor/bin/kinetis encryption:key`, which prints
an `ENCRYPTION_KEY=` line and writes no file. A malformed key fails at
boot. See [.env.example](.env.example).

## Installation

```sh
composer require kinetis/encryption
```

Requires PHP 8.5 or 8.6 with `ext-sodium`. Full documentation, including
key rotation and an encrypted cookie:
[kinetis.dev/docs/encryption.html](https://kinetis.dev/docs/encryption.html).

## License

MIT. See [LICENSE](LICENSE).
