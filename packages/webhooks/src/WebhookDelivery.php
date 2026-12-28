<?php

declare(strict_types=1);

namespace Kinetis\Webhooks;

use Amp\Http\Client\Connection\ConnectionLimitingPool;
use Amp\Http\Client\Connection\DefaultConnectionFactory;
use Amp\Http\Client\DelegateHttpClient;
use Amp\Http\Client\PooledHttpClient;
use Amp\Socket\ClientTlsContext;
use Amp\Socket\ConnectContext;
use Amp\Socket\ConnectException;
use InvalidArgumentException;
use Kinetis\Config\Config;
use Kinetis\Queue\Exception\RetryLater;
use Kinetis\RevoltHttpClient\AmpHttpClientFactory;
use Kinetis\RevoltHttpClient\Exception\HttpRequestException;
use Kinetis\RevoltHttpClient\Http;
use Kinetis\Webhooks\Exception\DeniedDestination;
use SensitiveParameter;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Sends one signed delivery attempt through the SSRF guard. One instance
 * per process, bound by PackageBootstrap: it holds the guarded
 * connection pool and nothing request- or endpoint-specific.
 *
 * Each attempt is one POST of the job's exact body bytes as
 * `application/json`, with webhook-id, a fresh webhook-timestamp, and a
 * webhook-signature carrying one `v1,` signature per endpoint secret. No
 * redirect is followed, nothing is retried inside the attempt (the queue
 * owns retries), the response body is never read and is capped at
 * MAX_RESPONSE_BYTES, and the whole attempt shares one timeout.
 */
final readonly class WebhookDelivery
{
    /**
     * The attempt cap to push DeliverWebhook with: the first attempt and
     * one retry per SCHEDULE_SECONDS entry. QUEUE_MAX_ATTEMPTS defaults
     * to 0, which would give up after the first failure.
     */
    public const int MAX_ATTEMPTS = 9;

    /**
     * The delay after failed attempt n is entry n - 1, with ±10% jitter:
     * the Standard Webhooks example schedule, held at RetryLater::MAX_SECONDS
     * (ten hours) where the example grows past it. About 47.5 hours from
     * the first attempt to the ninth.
     */
    public const array SCHEDULE_SECONDS = [5, 300, 1800, 7200, 18000, 36000, 36000, 36000];

    public const int MAX_RESPONSE_BYTES = 65536;

    public const float DEFAULT_TIMEOUT_SECONDS = 15.0;

    private Http $http;

    /**
     * $transport is a client built by transport() over the same $guard,
     * when the receiver needs a TLS context of its own (a private CA, a
     * client certificate).
     */
    public function __construct(
        private GuardedSocketConnector $guard,
        float $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS,
        ?HttpClientInterface $transport = null,
    ) {
        $this->http = new Http($transport ?? self::transport($guard))
            ->withTimeout($timeoutSeconds)
            ->withMaxResponseBytes(self::MAX_RESPONSE_BYTES);
    }

    /**
     * WEBHOOKS_TIMEOUT_SECONDS (default 15) bounds an attempt;
     * WEBHOOKS_ALLOW_PRIVATE_NETWORKS (default false) admits http and
     * internal addresses, for development and tests only.
     */
    public static function fromConfig(Config $config): self
    {
        $timeout = $config->float('WEBHOOKS_TIMEOUT_SECONDS', self::DEFAULT_TIMEOUT_SECONDS);

        if (!($timeout > 0.0)) {
            throw new InvalidArgumentException('WEBHOOKS_TIMEOUT_SECONDS must be a positive number of seconds.');
        }

        return new self(new GuardedSocketConnector($config->bool('WEBHOOKS_ALLOW_PRIVATE_NETWORKS', false)), $timeout);
    }

    /**
     * The Symfony client every delivery goes through: amphp's pool over
     * $guard, verifying the peer against the URL host with $tls. Symfony's
     * own connection options (verify_peer, cafile, bindto, proxy,
     * resolve) configure a pool this replaces, so they have no effect
     * here; $tls is where TLS settings go.
     */
    public static function transport(GuardedSocketConnector $guard, ClientTlsContext $tls = new ClientTlsContext('')): HttpClientInterface
    {
        $context = new ConnectContext()->withTcpNoDelay()->withTlsContext($tls);

        return AmpHttpClientFactory::create(
            clientConfigurator: static fn (): DelegateHttpClient => new PooledHttpClient(
                ConnectionLimitingPool::byAuthority(6, new DefaultConnectionFactory($guard, $context)),
            ),
        );
    }

    /**
     * One attempt. Returns the status and the raw Retry-After header.
     *
     * @return array{status: int, retryAfter: ?string}
     *
     * @throws DeniedDestination when the scheme or a resolved address is refused
     * @throws ConnectException when the host does not resolve
     * @throws HttpRequestException when no response arrived in time
     */
    public function send(#[SensitiveParameter] WebhookEndpoint $endpoint, string $messageId, string $body): array
    {
        $parts = parse_url($endpoint->url);
        \assert(\is_array($parts) && isset($parts['scheme'], $parts['host']));
        $scheme = strtolower($parts['scheme']);

        if ($scheme !== 'https' && !$this->guard->allowPrivateNetworks) {
            throw DeniedDestination::scheme($scheme);
        }

        // Vetted here as well as at connect time: the HTTP client reports
        // a connect-time refusal as an ordinary transport failure, and a
        // refusal must end the delivery rather than be retried.
        $this->guard->resolve($parts['host']);

        $timestamp = time();
        $keys = array_map(Signature::key(...), $endpoint->secrets);

        $response = $this->http->send('POST', $endpoint->url, [
            'body' => $body,
            'headers' => [
                'Content-Type' => 'application/json',
                'webhook-id' => $messageId,
                'webhook-timestamp' => (string) $timestamp,
                'webhook-signature' => Signature::header($keys, $messageId, $timestamp, $body),
            ],
        ]);

        try {
            return ['status' => $response->status(), 'retryAfter' => $response->header('Retry-After')];
        } finally {
            $response->discard();
        }
    }

    /**
     * The delay after failed attempt $attempt (1-indexed): its schedule
     * entry ±10%, the last entry past the end, never above
     * RetryLater::MAX_SECONDS.
     */
    public static function retryDelaySeconds(int $attempt): int
    {
        if ($attempt < 1) {
            throw new InvalidArgumentException("An attempt number starts at 1, got {$attempt}.");
        }

        $base = self::SCHEDULE_SECONDS[min($attempt, \count(self::SCHEDULE_SECONDS)) - 1];
        $jitter = intdiv($base, 10);

        return min(RetryLater::MAX_SECONDS, $base + random_int(-$jitter, $jitter));
    }
}
