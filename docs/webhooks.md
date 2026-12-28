# Webhooks

````{note}
Not part of core. Install it separately:

```{code-block} sh
composer require kinetis/webhooks
```
````

Signed [Standard Webhooks](https://www.standardwebhooks.com/) in both
directions. Outbound, each webhook is a `kinetis/queue` job that signs
and sends one attempt, retries across a receiver outage on the Standard
Webhooks schedule, and refuses to reach internal addresses. Inbound, a
verifier and a route middleware check a sender's signature before your
handler runs.

## Send a webhook

The application owns its subscriptions. Implement
`Kinetis\Webhooks\WebhookEndpoints` and bind it in `bootstrap.php`:

```{code-block} php
use Kinetis\Webhooks\WebhookEndpoint;
use Kinetis\Webhooks\WebhookEndpoints;

final readonly class SubscriptionEndpoints implements WebhookEndpoints
{
    public function __construct(private SubscriptionRepository $subscriptions) {}

    public function find(string $endpointId): ?WebhookEndpoint
    {
        $subscription = $this->subscriptions->findActive($endpointId);

        return $subscription === null
            ? null
            : new WebhookEndpoint($subscription->url, $subscription->secrets);
    }

    public function gone(string $endpointId): void
    {
        $this->subscriptions->disable($endpointId);
    }
}
```

Bind it per job, since it reads through request-scoped services such as
a repository ({doc}`container`):

```{code-block} php
use Kinetis\Container\RequestScope;

$app->onRequestScopeCreated(static function (RequestScope $scope): void {
    $scope->bind(WebhookEndpoints::class, SubscriptionEndpoints::class);
});
```

Push one `DeliverWebhook` per endpoint and event, with
`WebhookDelivery::MAX_ATTEMPTS`:

```{code-block} php
use Kinetis\Webhooks\DeliverWebhook;
use Kinetis\Webhooks\WebhookDelivery;

$this->queue->push(
    DeliverWebhook::create($endpointId, 'invoice.paid', ['invoice' => $invoiceId]),
    maxAttempts: WebhookDelivery::MAX_ATTEMPTS,
);
```

```{warning}
Pass `maxAttempts`. A job pushed without it uses `QUEUE_MAX_ATTEMPTS`,
which defaults to `0`, and a webhook would then be given up on after its
first failed attempt.
```

`DeliverWebhook::create()` assigns a `msg_` ID (26 random base32
characters) and encodes the body once:

```{code-block} json
{"type":"invoice.paid","timestamp":"2026-12-28T09:14:03.512044Z","data":{"invoice":"in_42"}}
```

`timestamp` is when the event occurred. Every attempt sends exactly these
bytes under the same `webhook-id`, so a receiver can deduplicate on it.

The job holds the endpoint ID, the message ID and the body. The URL and
secrets are read through `find()` at every attempt, so disabling an
endpoint or rotating a secret applies to the next attempt, and no secret
is stored in the queue, logged, or written to a failed-job record. The
body is marked `#[Sensitive]`, so a job the worker gives up on is logged
without the event data.

### Send only when the transaction commits

A webhook pushed inside a database transaction that later rolls back
announces something that never happened. With `kinetis/queue-sql`,
`SqlQueue::pushOn()` writes the job in the same transaction as the change
it reports ({doc}`queue-sql`):

```{code-block} php
use Kinetis\Persistence\Contract\SqlTransaction;

$this->transactions->transaction($this->db, function (SqlTransaction $tx) use ($invoiceId, $endpointId): void {
    $tx->execute('UPDATE invoices SET status = ? WHERE id = ?', ['paid', $invoiceId]);

    $this->queue->pushOn(
        $tx,
        DeliverWebhook::create($endpointId, 'invoice.paid', ['invoice' => $invoiceId]),
        maxAttempts: WebhookDelivery::MAX_ATTEMPTS,
    );
});
```

## What each attempt sends

One `POST` to the endpoint URL with `Content-Type: application/json` and
three headers:

```{code-block} text
webhook-id: msg_2kq7v5x3m4c6b7n2p4r6t7w2y4
webhook-timestamp: 1798452843
webhook-signature: v1,K5oZfzN95Z9UVu1EsfQmfVNQhnkZ2pj9o9NDN/H/pI4=
```

`webhook-timestamp` is the time of this attempt. Each signature is
base64 of HMAC-SHA256 over `<webhook-id>.<webhook-timestamp>.<body>`,
keyed with the decoded secret. An endpoint with two secrets gets two
space-separated `v1,` signatures.

The attempt follows no redirect and is not retried inside itself; the
queue owns retries. `WEBHOOKS_TIMEOUT_SECONDS` (default `15`) bounds the
whole attempt, connection and TLS included. The response body is
discarded unread, capped at 64 KiB.

## Outcomes and retries

| Result of the attempt | What happens |
| --- | --- |
| `find()` returns null | The job is acked; nothing is sent or dispatched |
| `2xx` | Acked; `WebhookDelivered` |
| `410 Gone` | `gone()` is called; acked; `WebhookDeliveryFailed` with `WebhookFailure::Gone` |
| Destination refused by the SSRF guard | Acked; `WebhookDeliveryFailed` with `WebhookFailure::Refused` |
| `429`, `502`, `503` or `504` with `Retry-After: <seconds>` | Retried after that many seconds, at most 36,000 |
| Any other status, `3xx` included, a timeout, or a connection failure | Retried on the schedule below |
| A failure on the last attempt | `WebhookDeliveryFailed` with `WebhookFailure::Exhausted`; the queue fails the job |

The events live in `Kinetis\Webhooks\Events` and carry the endpoint ID,
message ID, attempt number and the status, when one arrived (see
{doc}`events`). A listener that throws is logged and does not change the
outcome, so a delivered webhook is not sent again because of it.

A failure is retried by throwing `RetryLater` ({doc}`queue`), after
these delays, each ±10%:

| After attempt | Delay |
| --- | --- |
| 1 | 5 seconds |
| 2 | 5 minutes |
| 3 | 30 minutes |
| 4 | 2 hours |
| 5 | 5 hours |
| 6 to 8 | 10 hours |

The ninth attempt is the last, about 37.5 hours after the first. This is
the Standard Webhooks example schedule held at ten hours,
`RetryLater::MAX_SECONDS`, where the example grows to 14, 20 and 24
hours. A `Retry-After` in HTTP-date form falls back to the schedule. A
delay is a floor: the job runs once a worker is free after it.

Every queue backend holds a ten-hour delay:

| Backend | Longest release delay |
| --- | --- |
| SQL | No limit of its own |
| Redis | No limit of its own |
| RabbitMQ | 4,194,303 seconds |
| SQS | 43,200 seconds, and never past twelve hours from when the message was received |

[Choose the retry delay in the handler](queue.md#choose-the-retry-delay-in-the-handler)
explains the SQS limit.

## The SSRF guard

Subscribers choose their own URLs, so every attempt goes through
`Kinetis\Webhooks\GuardedSocketConnector`, an amphp socket connector
that resolves the host itself and connects only to an address it has
checked:

- The host is resolved for both A and AAAA records through `amphp/dns`,
  which does not block the worker.
- The attempt is refused when **any** resolved address is denied, so a
  name answering with one public and one internal address cannot be
  steered to the internal one. An IP-literal host is checked the same
  way.
- The connection goes to the checked address. The TLS server name (SNI)
  and certificate verification stay on the URL host.

Denied: loopback (`127.0.0.0/8`, `::1`), private (`10.0.0.0/8`,
`172.16.0.0/12`, `192.168.0.0/16`, `fc00::/7`), link-local and cloud
metadata (`169.254.0.0/16`, `fe80::/10`, `fd00:ec2::254`), shared
(`100.64.0.0/10`), `0.0.0.0/8`, `::`, multicast, broadcast, the deprecated
site-local `fec0::/10`, and an IPv4 address embedded in IPv6
(`::ffff:a.b.c.d`, `::a.b.c.d`, `64:ff9b::/96`) that falls in any IPv4
range above. An endpoint URL must also be `https`.

A refusal ends the delivery: it is not retried. An address that changes
to a denied one between the check and the connection (DNS rebinding) is
refused at connect time, and the next attempt's check reports it.

`WEBHOOKS_ALLOW_PRIVATE_NETWORKS=true` admits `http` and every address.
Set it only in development and tests, for a receiver on your own
network.

The guarded client replaces the connection pool Symfony's `AmpHttpClient`
would build, so Symfony's `verify_peer`, `cafile`, `bindto` and `resolve`
options do not apply to it.

```{warning}
Run the webhook worker with no `HTTPS_PROXY`, `HTTP_PROXY` or `ALL_PROXY`
(in either case) in its environment. Symfony reads them
for every request and, without `amphp/http-tunnel` installed, refuses the
request, so no delivery succeeds and every webhook retries until its
attempts run out.
```

To trust a private CA or present a client certificate, build the
transport with your own TLS context:

```{code-block} php
use Amp\Socket\ClientTlsContext;
use Kinetis\Webhooks\GuardedSocketConnector;
use Kinetis\Webhooks\WebhookDelivery;

$guard = new GuardedSocketConnector();
$tls = new ClientTlsContext('')->withCaFile('/etc/ssl/partner-ca.pem');

$app->instance(WebhookDelivery::class, new WebhookDelivery($guard, transport: WebhookDelivery::transport($guard, $tls)));
```

`WebhookDelivery` is bound once per process, holds the connection pool
and no endpoint or request data, and is shared by every delivery the
worker runs.

## Rotate a secret

A secret is `whsec_` followed by the base64 encoding of 24 to 64 random
bytes:

```{code-block} php
$secret = 'whsec_' . base64_encode(random_bytes(32));
```

`WebhookEndpoint` refuses anything else. Every secret the endpoint lists
signs each attempt, and a receiver accepts a webhook when any signature
verifies. To rotate, list the new secret first and keep the old one
until the receiver has switched, then remove it.

## Verify an inbound webhook

Subclass `Kinetis\Webhooks\Http\VerifyStandardWebhook` once per sender,
returning that sender's secrets, and attach it to the route:

```{code-block} php
use Kinetis\Config\Config;
use Kinetis\Webhooks\Http\VerifyStandardWebhook;

final class VerifyBillingWebhook extends VerifyStandardWebhook
{
    public function __construct(private Config $config) {}

    protected function secrets(): array
    {
        return [$this->config->required('BILLING_WEBHOOK_SECRET')];
    }
}
```

```{code-block} php
use Kinetis\Http\Attributes\{Middleware, Post};
use Psr\Http\Message\ServerRequestInterface;

final readonly class BillingWebhookController
{
    #[Post('/webhooks/billing')]
    #[Middleware(VerifyBillingWebhook::class)]
    public function receive(ServerRequestInterface $request): array
    {
        $event = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
        // ...

        return [];
    }
}
```

The middleware admits a request when `webhook-id`, `webhook-timestamp`
and `webhook-signature` are present, the timestamp is within five minutes
of the server clock, and at least one `v1,` signature matches one secret
over the exact body bytes. Signatures of other versions are ignored.
Anything else is answered `401` with an
`application/problem+json` document naming the check that failed. The
body stream is rewound, so the handler reads it whole.

To verify elsewhere, or with another tolerance, use the verifier
directly; it throws `Exception\InvalidWebhookSignature`:

```{code-block} php
use Kinetis\Webhooks\StandardWebhookVerifier;

new StandardWebhookVerifier([$secret], toleranceSeconds: 120)->verify($request);
```

A verified webhook can still arrive more than once, because senders
retry. Record each `webhook-id` you have processed and skip a repeat
where processing twice matters.

## Configuring

```{code-block} text
WEBHOOKS_TIMEOUT_SECONDS=15
WEBHOOKS_ALLOW_PRIVATE_NETWORKS=false
```

`WEBHOOKS_TIMEOUT_SECONDS` is the budget for one attempt, in seconds; it
must be positive. Both are read once, when the package registers
`WebhookDelivery` at boot.

## See also

- {doc}`queue`: workers, attempts, `RetryLater` and failed jobs.
- {doc}`queue-sql`: `pushOn()` and transactional enqueueing.
- {doc}`revolt-http-client`: the client each attempt is sent with.
- {doc}`events`: listening for `WebhookDelivered` and `WebhookDeliveryFailed`.
