<?php

declare(strict_types=1);

namespace Kinetis\Encryption;

use InvalidArgumentException;
use Kinetis\Config\Config;
use SodiumException;

/**
 * Authenticated string encryption with XChaCha20-Poly1305-IETF. A value
 * is `v1.` followed by base64url without padding of the 24-byte random
 * nonce and the ciphertext with its 16-byte tag. The purpose is the
 * associated data, so a value made for one purpose never decrypts under
 * another.
 *
 * The first key encrypts; every key decrypts, the first one tried first.
 * Immutable and request-neutral: one instance serves the whole process.
 */
final readonly class Encrypter
{
    private const string PREFIX = 'v1.';

    private const int KEY_BYTES = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES;

    private const int NONCE_BYTES = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;

    private const int TAG_BYTES = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES;

    /** @var non-empty-list<string> */
    private array $keys;

    /**
     * @param string $key the 32 raw bytes that encrypt and decrypt
     * @param list<string> $previousKeys 32 raw bytes each; decrypt only
     * @throws InvalidArgumentException when a key is not 32 bytes
     */
    public function __construct(
        #[\SensitiveParameter] string $key,
        #[\SensitiveParameter] array $previousKeys = [],
    ) {
        $keys = [$key, ...$previousKeys];

        foreach ($keys as $candidate) {
            if (strlen($candidate) !== self::KEY_BYTES) {
                throw new InvalidArgumentException('An encryption key must be exactly ' . self::KEY_BYTES . ' bytes.');
            }
        }

        $this->keys = $keys;
    }

    /**
     * Reads `ENCRYPTION_KEY` and `ENCRYPTION_PREVIOUS_KEYS`; null when no
     * `ENCRYPTION_KEY` is set.
     *
     * @throws InvalidArgumentException naming the variable, never its
     *     value, when a key is not base64url without padding of 32 bytes,
     *     a previous-key entry is empty, or previous keys are set without
     *     a current key
     */
    public static function fromConfig(Config $config): ?self
    {
        $current = $config->string('ENCRYPTION_KEY', '');
        $previous = $config->string('ENCRYPTION_PREVIOUS_KEYS', '');

        if ($current === '') {
            if ($previous !== '') {
                throw new InvalidArgumentException(
                    'ENCRYPTION_PREVIOUS_KEYS is set without ENCRYPTION_KEY; previous keys only decrypt alongside a current key.',
                );
            }

            return null;
        }

        $previousKeys = [];

        if ($previous !== '') {
            foreach (explode(',', $previous) as $entry) {
                $previousKeys[] = self::decodeKey(trim($entry), 'ENCRYPTION_PREVIOUS_KEYS');
            }
        }

        return new self(self::decodeKey($current, 'ENCRYPTION_KEY'), $previousKeys);
    }

    /**
     * A new random key in the `ENCRYPTION_KEY` encoding.
     */
    public static function generateKey(): string
    {
        return sodium_bin2base64(
            sodium_crypto_aead_xchacha20poly1305_ietf_keygen(),
            SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING,
        );
    }

    /**
     * @throws InvalidArgumentException when $purpose is empty
     */
    public function encrypt(#[\SensitiveParameter] string $plaintext, string $purpose): string
    {
        self::assertPurpose($purpose);
        $nonce = random_bytes(self::NONCE_BYTES);
        $sealed = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plaintext, $purpose, $nonce, $this->keys[0]);

        return self::PREFIX . sodium_bin2base64($nonce . $sealed, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
    }

    /**
     * The plaintext, or null when $ciphertext is not a value one of the
     * keys made for $purpose: malformed, tampered, made for another
     * purpose, or made under a key this instance does not hold.
     *
     * @throws InvalidArgumentException when $purpose is empty
     */
    public function decrypt(string $ciphertext, string $purpose): ?string
    {
        self::assertPurpose($purpose);

        if (!str_starts_with($ciphertext, self::PREFIX)) {
            return null;
        }

        try {
            $raw = sodium_base642bin(substr($ciphertext, strlen(self::PREFIX)), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        } catch (SodiumException) {
            return null;
        }

        if (strlen($raw) < self::NONCE_BYTES + self::TAG_BYTES) {
            return null;
        }

        $nonce = substr($raw, 0, self::NONCE_BYTES);
        $sealed = substr($raw, self::NONCE_BYTES);

        foreach ($this->keys as $key) {
            $plaintext = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt($sealed, $purpose, $nonce, $key);

            if ($plaintext !== false) {
                return $plaintext;
            }
        }

        return null;
    }

    private static function assertPurpose(string $purpose): void
    {
        if ($purpose === '') {
            throw new InvalidArgumentException('The encryption purpose must not be empty.');
        }
    }

    /**
     * The decoding error is not chained: nothing from the value reaches
     * the exception.
     */
    private static function decodeKey(#[\SensitiveParameter] string $encoded, string $variable): string
    {
        if ($encoded === '') {
            throw new InvalidArgumentException("{$variable} has an empty entry.");
        }

        try {
            $key = sodium_base642bin($encoded, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        } catch (SodiumException) {
            throw new InvalidArgumentException("{$variable} must be base64url without padding; generate one with `php vendor/bin/kinetis encryption:key`.");
        }

        if (strlen($key) !== self::KEY_BYTES) {
            throw new InvalidArgumentException(
                "{$variable} must encode exactly " . self::KEY_BYTES . ' bytes; generate one with `php vendor/bin/kinetis encryption:key`.',
            );
        }

        return $key;
    }
}
