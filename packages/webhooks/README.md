<p align="center">
  <img src="logo.svg" alt="Kinetis" width="420">
</p>

<p align="center">
  <strong>kinetis/webhooks</strong>
  <br>
  <strong>Signed Standard Webhooks for Kinetis, sent through an SSRF guard</strong>
</p>

<p align="center">
  <a href="https://packagist.org/packages/kinetis/webhooks"><img src="https://img.shields.io/packagist/v/kinetis/webhooks?label=version" alt="Packagist Version"></a>
  <a href="https://packagist.org/packages/kinetis/webhooks"><img src="https://img.shields.io/packagist/dt/kinetis/webhooks" alt="Packagist Downloads"></a>
  <a href="https://packagist.org/packages/kinetis/webhooks"><img src="https://img.shields.io/packagist/php-v/kinetis/webhooks" alt="PHP Version"></a>
  <a href="https://packagist.org/packages/kinetis/webhooks"><img src="https://img.shields.io/packagist/l/kinetis/webhooks" alt="License"></a>
  <a href="https://github.com/kinetis-dev/kinetis/actions/workflows/ci.yml"><img src="https://github.com/kinetis-dev/kinetis/actions/workflows/ci.yml/badge.svg" alt="CI"></a>
</p>

---

Part of [Kinetis](https://kinetis.dev/), a non-blocking PHP framework for
API-first applications, developed in the
[kinetis-dev/kinetis](https://github.com/kinetis-dev/kinetis) monorepo.

[Standard Webhooks](https://www.standardwebhooks.com/) in both
directions:

- **Outbound.** `DeliverWebhook` is a [`kinetis/queue`](https://github.com/kinetis-dev/queue)
  job: one signed `POST` per attempt, retried on the Standard Webhooks
  schedule (5 seconds up to 10 hours, nine attempts), honouring a
  `Retry-After` of seconds, and settled for good on `2xx` or `410 Gone`.
  Every connection goes through `GuardedSocketConnector`, which refuses a
  host when any of its A or AAAA addresses is loopback, private,
  link-local, cloud metadata or otherwise internal, and dials only the
  address it checked.
- **Inbound.** `StandardWebhookVerifier`, and the
  `VerifyStandardWebhook` route middleware that answers `401` for a
  request it cannot verify.

```php
use Kinetis\Webhooks\DeliverWebhook;
use Kinetis\Webhooks\WebhookDelivery;

$queue->push(
    DeliverWebhook::create($endpointId, 'invoice.paid', ['invoice' => $invoiceId]),
    maxAttempts: WebhookDelivery::MAX_ATTEMPTS,
);
```

The application implements `WebhookEndpoints`, which returns each
endpoint's URL and `whsec_` secrets at every attempt. Secrets never enter
the queued job, the logs or a failed-job record.

## Configuration

| Key | Default | Purpose |
| --- | --- | --- |
| `WEBHOOKS_TIMEOUT_SECONDS` | `15` | The budget for one delivery attempt, in seconds. |
| `WEBHOOKS_ALLOW_PRIVATE_NETWORKS` | `false` | Admits `http` and internal addresses. Development and tests only. |

See [.env.example](.env.example).

## Installation

```sh
composer require kinetis/webhooks
```

Requires PHP 8.5 or 8.6 and a queue worker running. Full documentation:
[kinetis.dev/docs/webhooks.html](https://kinetis.dev/docs/webhooks.html).

## License

MIT. See [LICENSE](LICENSE).
