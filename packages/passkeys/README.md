<p align="center">
  <img src="logo.svg" alt="Kinetis" width="420">
</p>

<p align="center">
  <strong>kinetis/passkeys</strong>
  <br>
  <strong>Passkey registration and sign-in for Kinetis</strong>
</p>

<p align="center">
  <a href="https://packagist.org/packages/kinetis/passkeys"><img src="https://img.shields.io/packagist/v/kinetis/passkeys?label=version" alt="Packagist Version"></a>
  <a href="https://packagist.org/packages/kinetis/passkeys"><img src="https://img.shields.io/packagist/dt/kinetis/passkeys" alt="Packagist Downloads"></a>
  <a href="https://packagist.org/packages/kinetis/passkeys"><img src="https://img.shields.io/packagist/php-v/kinetis/passkeys" alt="PHP Version"></a>
  <a href="https://packagist.org/packages/kinetis/passkeys"><img src="https://img.shields.io/packagist/l/kinetis/passkeys" alt="License"></a>
  <a href="https://github.com/kinetis-dev/kinetis/actions/workflows/ci.yml"><img src="https://github.com/kinetis-dev/kinetis/actions/workflows/ci.yml/badge.svg" alt="CI"></a>
</p>

---

Part of [Kinetis](https://kinetis.dev/), a non-blocking PHP framework for
API-first applications, developed in the
[kinetis-dev/kinetis](https://github.com/kinetis-dev/kinetis) monorepo.

WebAuthn passkeys over
[web-auth/webauthn-lib](https://github.com/web-auth/webauthn-lib).
`PasskeyCeremonies` makes registration and sign-in options for the
browser and verifies its responses; a verified sign-in calls
[`kinetis/session`](https://github.com/kinetis-dev/session)'s
`Session::signIn()`. User verification and discoverable credentials are
required, attestation is `none`, and each challenge is single use and
expires. `register()` and `login()` return `null` for every rejection
and log the reason at `debug`. Passkeys are stored in a
`kinetis_passkeys` table through
[`kinetis/persistence`](https://github.com/kinetis-dev/persistence);
migration stubs are in `resources/migrations/`.

```php
$options = $passkeys->loginOptions($session);           // to startAuthentication()
$userId = $passkeys->login($session, $browserResponse);  // null when refused
```

The package ships no routes: the controllers and pages are the
application's.

## Configuration

| Key | Default | Purpose |
| --- | --- | --- |
| `PASSKEY_RP_ID` | *(unset: inert)* | The relying party ID, such as `example.com`. |
| `PASSKEY_RP_NAME` | the RP ID | The name shown while creating a passkey. |
| `PASSKEY_ORIGINS` | *(required)* | Comma-separated exact origins on the RP ID: https, or `http://localhost:<port>` for the `localhost` RP ID. |
| `PASSKEY_CHALLENGE_TTL` | `300` | Seconds an options response can be answered. |
| `PASSKEY_DB_CONNECTION` | `default` | The connection holding `kinetis_passkeys`. |

Invalid settings fail at boot. See [.env.example](.env.example).

## Installation

```sh
composer require kinetis/passkeys
```

Requires PHP 8.5 or 8.6, `kinetis/session` with a session driver, and a
MySQL or PostgreSQL connection. Full documentation, with controller and
browser examples:
[kinetis.dev/docs/passkeys.html](https://kinetis.dev/docs/passkeys.html).

## License

MIT. See [LICENSE](LICENSE).
