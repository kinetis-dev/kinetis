<?php

declare(strict_types=1);

namespace Kinetis\Encryption\Tests;

use InvalidArgumentException;
use Kinetis\Encryption\Encrypter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EncrypterTest extends TestCase
{
    private const string PURPOSE = 'token:github';

    public function test_a_value_round_trips(): void
    {
        $encrypter = new Encrypter(self::key('a'));

        self::assertSame('secret token', $encrypter->decrypt($encrypter->encrypt('secret token', self::PURPOSE), self::PURPOSE));
    }

    public function test_an_empty_plaintext_round_trips_as_an_empty_string(): void
    {
        $encrypter = new Encrypter(self::key('a'));

        self::assertSame('', $encrypter->decrypt($encrypter->encrypt('', self::PURPOSE), self::PURPOSE));
    }

    public function test_the_format_is_the_prefix_then_unpadded_base64url_of_nonce_and_sealed_box(): void
    {
        $value = new Encrypter(self::key('a'))->encrypt('abc', self::PURPOSE);

        self::assertStringStartsWith('v1.', $value);
        self::assertMatchesRegularExpression('/^v1\.[A-Za-z0-9_-]+$/D', $value);
        self::assertSame(24 + 3 + 16, strlen(sodium_base642bin(substr($value, 3), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING)));
    }

    public function test_each_encryption_uses_a_fresh_nonce(): void
    {
        $encrypter = new Encrypter(self::key('a'));
        $first = $encrypter->encrypt('same', self::PURPOSE);
        $second = $encrypter->encrypt('same', self::PURPOSE);

        self::assertNotSame($first, $second);
        self::assertNotSame(self::nonceOf($first), self::nonceOf($second));
    }

    public function test_a_value_does_not_decrypt_under_another_purpose(): void
    {
        $encrypter = new Encrypter(self::key('a'));

        self::assertNull($encrypter->decrypt($encrypter->encrypt('secret', 'cookie:a'), 'cookie:b'));
    }

    public function test_encrypting_with_an_empty_purpose_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The encryption purpose must not be empty.');

        new Encrypter(self::key('a'))->encrypt('secret', '');
    }

    public function test_decrypting_with_an_empty_purpose_is_refused(): void
    {
        $encrypter = new Encrypter(self::key('a'));
        $value = $encrypter->encrypt('secret', self::PURPOSE);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The encryption purpose must not be empty.');

        $encrypter->decrypt($value, '');
    }

    /**
     * Byte offsets into the decoded nonce || ciphertext || tag of a
     * three-byte plaintext.
     *
     * @return iterable<string, array{int}>
     */
    public static function tamperedOffsets(): iterable
    {
        yield 'first nonce byte' => [0];
        yield 'last nonce byte' => [23];
        yield 'ciphertext byte' => [25];
        yield 'first tag byte' => [27];
        yield 'last tag byte' => [42];
    }

    #[DataProvider('tamperedOffsets')]
    public function test_a_flipped_bit_anywhere_in_the_payload_fails(int $offset): void
    {
        $encrypter = new Encrypter(self::key('a'));
        $raw = sodium_base642bin(substr($encrypter->encrypt('abc', self::PURPOSE), 3), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        $raw[$offset] = chr(ord($raw[$offset]) ^ 0x01);

        self::assertNull($encrypter->decrypt('v1.' . sodium_bin2base64($raw, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING), self::PURPOSE));
    }

    /**
     * @return iterable<string, array{callable(string): string}>
     */
    public static function malformedValues(): iterable
    {
        yield 'empty string' => [static fn (string $value): string => ''];
        yield 'prefix only' => [static fn (string $value): string => 'v1.'];
        yield 'missing prefix' => [static fn (string $value): string => substr($value, 3)];
        yield 'other version' => [static fn (string $value): string => 'v2.' . substr($value, 3)];
        yield 'altered prefix' => [static fn (string $value): string => 'V1.' . substr($value, 3)];
        yield 'invalid base64 character' => [static fn (string $value): string => substr($value, 0, -1) . '*'];
        yield 'standard base64 character' => [static fn (string $value): string => 'v1.+' . substr($value, 4)];
        yield 'padding appended' => [static fn (string $value): string => $value . '='];
        yield 'truncated by one character' => [static fn (string $value): string => substr($value, 0, -1)];
        yield 'truncated to the nonce' => [static fn (string $value): string => 'v1.' . sodium_bin2base64(random_bytes(24), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING)];
        yield 'one byte short of nonce and tag' => [static fn (string $value): string => 'v1.' . sodium_bin2base64(random_bytes(39), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING)];
    }

    /**
     * @param callable(string): string $mangle
     */
    #[DataProvider('malformedValues')]
    public function test_a_malformed_value_decrypts_to_null(callable $mangle): void
    {
        $encrypter = new Encrypter(self::key('a'));

        self::assertNull($encrypter->decrypt($mangle($encrypter->encrypt('abc', self::PURPOSE)), self::PURPOSE));
    }

    public function test_a_value_made_under_a_previous_key_decrypts_after_rotation(): void
    {
        $value = new Encrypter(self::key('old'))->encrypt('secret', self::PURPOSE);
        $rotated = new Encrypter(self::key('new'), [self::key('older'), self::key('old')]);

        self::assertSame('secret', $rotated->decrypt($value, self::PURPOSE));
    }

    public function test_a_value_made_under_an_unknown_key_decrypts_to_null(): void
    {
        $value = new Encrypter(self::key('other'))->encrypt('secret', self::PURPOSE);
        $encrypter = new Encrypter(self::key('new'), [self::key('old')]);

        self::assertNull($encrypter->decrypt($value, self::PURPOSE));
    }

    public function test_new_values_are_made_under_the_current_key(): void
    {
        $value = new Encrypter(self::key('new'), [self::key('old')])->encrypt('secret', self::PURPOSE);

        self::assertNull(new Encrypter(self::key('old'))->decrypt($value, self::PURPOSE));
        self::assertSame('secret', new Encrypter(self::key('new'))->decrypt($value, self::PURPOSE));
    }

    public function test_a_current_key_of_the_wrong_length_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('An encryption key must be exactly 32 bytes.');

        new Encrypter(str_repeat('k', 31));
    }

    public function test_a_previous_key_of_the_wrong_length_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('An encryption key must be exactly 32 bytes.');

        new Encrypter(self::key('a'), [str_repeat('k', 33)]);
    }

    public function test_a_generated_key_is_32_bytes_of_unpadded_base64url(): void
    {
        $encoded = Encrypter::generateKey();

        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/D', $encoded);
        self::assertSame(32, strlen(sodium_base642bin($encoded, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING)));
        self::assertNotSame($encoded, Encrypter::generateKey());
    }

    private static function key(string $seed): string
    {
        return hash('sha256', $seed, true);
    }

    private static function nonceOf(string $value): string
    {
        return substr(sodium_base642bin(substr($value, 3), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING), 0, 24);
    }
}
