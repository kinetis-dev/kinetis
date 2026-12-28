<?php

declare(strict_types=1);

namespace Kinetis\Webhooks\Tests;

use InvalidArgumentException;
use Kinetis\Webhooks\Signature;
use Kinetis\Webhooks\WebhookEndpoint;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The vectors are the official Standard Webhooks library tests
 * (libraries/php/tests/WebhookTest.php and libraries/go/webhook_test.go
 * in github.com/standard-webhooks/standard-webhooks). The public test
 * secret is split so secret scanners do not report it as a credential.
 */
final class SignatureTest extends TestCase
{
    public const string SECRET = 'whsec_' . 'MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw';

    public const string MESSAGE_ID = 'msg_p5jXN8AQM9LWM0D4loKWxJek';

    public function test_the_official_signing_vector_is_reproduced_byte_for_byte(): void
    {
        self::assertSame(
            'v1,g0hM9SsE+OTPJTGt/tmIKtSyZlE3uFJELVlNIOLJ1OE=',
            Signature::sign(Signature::key(self::SECRET), self::MESSAGE_ID, 1614265330, '{"test": 2432232314}'),
        );
    }

    public function test_two_secrets_give_two_space_separated_signatures_in_order(): void
    {
        $second = 'whsec_' . base64_encode(str_repeat("\x01", 32));
        $keys = [Signature::key(self::SECRET), Signature::key($second)];

        self::assertSame(
            'v1,g0hM9SsE+OTPJTGt/tmIKtSyZlE3uFJELVlNIOLJ1OE= '
                . Signature::sign($keys[1], self::MESSAGE_ID, 1614265330, '{"test": 2432232314}'),
            Signature::header($keys, self::MESSAGE_ID, 1614265330, '{"test": 2432232314}'),
        );
    }

    public function test_secret_lengths_at_the_standard_bounds_are_accepted(): void
    {
        self::assertSame(24, \strlen(Signature::key('whsec_' . base64_encode(str_repeat('a', 24)))));
        self::assertSame(64, \strlen(Signature::key('whsec_' . base64_encode(str_repeat('a', 64)))));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformedSecrets(): iterable
    {
        yield 'no prefix' => ['MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw'];
        yield 'empty after the prefix' => ['whsec_'];
        yield '23 bytes' => ['whsec_' . base64_encode(str_repeat('a', 23))];
        yield '65 bytes' => ['whsec_' . base64_encode(str_repeat('a', 65))];
        yield 'base64url alphabet' => ['whsec_' . strtr(base64_encode(str_repeat("\xfb", 24)), '+/', '-_')];
        yield 'not base64' => ['whsec_' . str_repeat('!', 32)];
    }

    #[DataProvider('malformedSecrets')]
    public function test_a_malformed_secret_is_refused_without_quoting_it(string $secret): void
    {
        try {
            Signature::key($secret);
            self::fail('The secret was accepted.');
        } catch (InvalidArgumentException $e) {
            self::assertStringNotContainsString(substr($secret, 6) ?: '-', $e->getMessage());
        }
    }

    public function test_an_endpoint_refuses_a_malformed_url_or_secret(): void
    {
        foreach (['ftp://receiver.test/hook', '/relative', 'https://user:pass@receiver.test/', 'https:///nohost'] as $url) {
            try {
                new WebhookEndpoint($url, [self::SECRET]);
                self::fail("{$url} was accepted.");
            } catch (InvalidArgumentException) {
            }
        }

        $this->expectException(InvalidArgumentException::class);
        new WebhookEndpoint('https://receiver.test/hook', [self::SECRET, 'whsec_short']);
    }

    public function test_an_endpoint_needs_a_secret(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new WebhookEndpoint('https://receiver.test/hook', []);
    }
}
