<?php

declare(strict_types=1);

namespace Kinetis\Webhooks;

use InvalidArgumentException;
use SensitiveParameter;

/**
 * Where one subscriber receives webhooks, as the application's
 * WebhookEndpoints::find() returns it for each delivery attempt.
 *
 * $url is an absolute http or https URL with a host and no userinfo.
 * Delivery requires https unless WEBHOOKS_ALLOW_PRIVATE_NETWORKS is set;
 * that rule lives with the SSRF guard (GuardedSocketConnector) rather
 * than here, so this stays a plain value.
 *
 * $secrets are `whsec_` secrets, each the base64 encoding of 24 to 64
 * random bytes. Every one signs each attempt and the receiver accepts any
 * of them, which is how a secret rotates: put the new one first, keep the
 * old one until the receiver has switched, then drop it. They are read
 * at delivery time and never stored in the job, logged, or recorded.
 */
final readonly class WebhookEndpoint
{
    /**
     * @param non-empty-list<string> $secrets
     *
     * @throws InvalidArgumentException on a malformed URL or secret
     */
    public function __construct(
        public string $url,
        #[SensitiveParameter] public array $secrets,
    ) {
        $parts = parse_url($url);
        $scheme = \is_array($parts) ? strtolower($parts['scheme'] ?? '') : '';

        if (!\in_array($scheme, ['http', 'https'], true) || ($parts['host'] ?? '') === '' || isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidArgumentException('A webhook endpoint URL must be an absolute http or https URL with a host and no userinfo.');
        }

        // @phpstan-ignore function.alreadyNarrowedType, identical.alwaysFalse, booleanOr.alwaysFalse (PHP does not enforce the non-empty list type)
        if ($secrets === [] || !array_is_list($secrets)) {
            throw new InvalidArgumentException('A webhook endpoint needs a non-empty list of secrets.');
        }

        foreach ($secrets as $secret) {
            Signature::key($secret);
        }
    }
}
