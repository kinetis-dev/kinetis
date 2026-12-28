<?php

declare(strict_types=1);

namespace Kinetis\Webhooks;

use InvalidArgumentException;
use Kinetis\Webhooks\Exception\InvalidWebhookSignature;
use Psr\Http\Message\ServerRequestInterface;
use SensitiveParameter;

/**
 * Verifies an inbound Standard Webhooks request: the webhook-id,
 * webhook-timestamp and webhook-signature headers are present, the
 * timestamp is within $toleranceSeconds of this process's clock, and at
 * least one `v1,` entry of the space-separated signature list matches
 * one of $secrets over the exact body bytes. Entries of any other
 * version, and malformed entries, are skipped. Comparison is
 * hash_equals().
 *
 * It does not remember webhook-id values. A sender retries, so the same
 * webhook can arrive more than once; deduplicate on webhook-id where
 * processing it twice matters.
 */
final readonly class StandardWebhookVerifier
{
    /** @var non-empty-list<string> */
    private array $keys;

    /**
     * @param list<string> $secrets `whsec_` secrets; any of them verifies
     *
     * @throws InvalidArgumentException on a malformed secret, no secret, or a negative tolerance
     */
    public function __construct(
        #[SensitiveParameter] array $secrets,
        private int $toleranceSeconds = 300,
    ) {
        // @phpstan-ignore function.alreadyNarrowedType (PHP does not enforce the list type)
        if ($secrets === [] || !array_is_list($secrets)) {
            throw new InvalidArgumentException('A webhook verifier needs a non-empty list of secrets.');
        }

        if ($toleranceSeconds < 0) {
            throw new InvalidArgumentException("The timestamp tolerance must not be negative, got {$toleranceSeconds}.");
        }

        // A loop, not array_map(): array_map's frame would carry the secrets
        // in the exception trace when Signature::key() rejects one.
        $keys = [];

        foreach ($secrets as $secret) {
            $keys[] = Signature::key($secret);
        }

        $this->keys = $keys;
    }

    /**
     * Reads the body from the start and leaves the stream rewound, so the
     * handler behind it reads the same bytes.
     *
     * @throws InvalidWebhookSignature
     */
    public function verify(ServerRequestInterface $request): void
    {
        $id = $request->getHeaderLine('webhook-id');
        $timestamp = $request->getHeaderLine('webhook-timestamp');
        $signatures = $request->getHeaderLine('webhook-signature');

        if ($id === '' || $timestamp === '' || $signatures === '') {
            throw new InvalidWebhookSignature('The webhook-id, webhook-timestamp and webhook-signature headers are required.');
        }

        if (!ctype_digit($timestamp) || \strlen($timestamp) > 18) {
            throw new InvalidWebhookSignature('The webhook-timestamp header is not a Unix timestamp in seconds.');
        }

        if (abs(time() - (int) $timestamp) > $this->toleranceSeconds) {
            throw new InvalidWebhookSignature('The webhook-timestamp header is outside the accepted tolerance.');
        }

        $body = $request->getBody();

        if ($body->isSeekable()) {
            $body->rewind();
        }

        $bytes = $body->getContents();

        if ($body->isSeekable()) {
            $body->rewind();
        }

        $candidates = array_filter(explode(' ', $signatures), static fn (string $entry): bool => str_starts_with($entry, 'v1,'));

        foreach ($this->keys as $key) {
            $expected = Signature::sign($key, $id, $timestamp, $bytes);

            foreach ($candidates as $candidate) {
                if (hash_equals($expected, $candidate)) {
                    return;
                }
            }
        }

        throw new InvalidWebhookSignature('No v1 webhook signature matches a configured secret.');
    }
}
