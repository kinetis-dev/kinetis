<?php

declare(strict_types=1);

namespace Kinetis\Webhooks;

use InvalidArgumentException;
use SensitiveParameter;

/**
 * Standard Webhooks v1 symmetric signatures: base64 (standard alphabet,
 * padded) of HMAC-SHA256 over `<webhook-id>.<webhook-timestamp>.<body>`,
 * keyed with the decoded bytes of a `whsec_` secret.
 *
 * @internal shared by DeliverWebhook's sender and StandardWebhookVerifier.
 */
final class Signature
{
    public const string SECRET_PREFIX = 'whsec_';

    /** The Standard Webhooks bounds on a symmetric secret's length, in bytes. */
    public const int MIN_SECRET_BYTES = 24;

    public const int MAX_SECRET_BYTES = 64;

    private function __construct() {}

    /**
     * The key bytes of a `whsec_` secret. The message never quotes the
     * secret.
     *
     * @throws InvalidArgumentException when $secret is not `whsec_` and strict base64 of 24 to 64 bytes
     */
    public static function key(#[SensitiveParameter] string $secret): string
    {
        $bytes = str_starts_with($secret, self::SECRET_PREFIX)
            ? base64_decode(substr($secret, \strlen(self::SECRET_PREFIX)), true)
            : false;

        if ($bytes === false || \strlen($bytes) < self::MIN_SECRET_BYTES || \strlen($bytes) > self::MAX_SECRET_BYTES) {
            throw new InvalidArgumentException(
                'A webhook secret must be "' . self::SECRET_PREFIX . '" followed by the base64 encoding of '
                . self::MIN_SECRET_BYTES . ' to ' . self::MAX_SECRET_BYTES . ' random bytes.',
            );
        }

        return $bytes;
    }

    /** `v1,<base64 signature>`, as it appears in the webhook-signature header. */
    public static function sign(#[SensitiveParameter] string $key, string $id, int|string $timestamp, string $body): string
    {
        return 'v1,' . base64_encode(hash_hmac('sha256', "{$id}.{$timestamp}.{$body}", $key, true));
    }

    /**
     * The webhook-signature header value: one v1 signature per key, in
     * the given order, space-separated.
     *
     * @param list<string> $keys
     */
    public static function header(#[SensitiveParameter] array $keys, string $id, int $timestamp, string $body): string
    {
        return implode(' ', array_map(static fn (string $key): string => self::sign($key, $id, $timestamp, $body), $keys));
    }
}
