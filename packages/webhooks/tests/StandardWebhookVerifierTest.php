<?php

declare(strict_types=1);

namespace Kinetis\Webhooks\Tests;

use InvalidArgumentException;
use Kinetis\Webhooks\Exception\InvalidWebhookSignature;
use Kinetis\Webhooks\Signature;
use Kinetis\Webhooks\StandardWebhookVerifier;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The accept and reject cases follow the official library tests
 * (libraries/php/tests/WebhookTest.php): their secret, ID and payload,
 * signed at the current time.
 */
final class StandardWebhookVerifierTest extends TestCase
{
    private const string PAYLOAD = '{"test": 2432232315}';

    /**
     * @param array<string, string> $overrides header => value, '' removes it
     */
    private static function request(string $body = self::PAYLOAD, ?int $timestamp = null, array $overrides = []): ServerRequest
    {
        $timestamp ??= time();
        $headers = [
            'webhook-id' => SignatureTest::MESSAGE_ID,
            'webhook-timestamp' => (string) $timestamp,
            'webhook-signature' => Signature::sign(Signature::key(SignatureTest::SECRET), SignatureTest::MESSAGE_ID, $timestamp, self::PAYLOAD),
        ];

        foreach ($overrides as $name => $value) {
            $headers[$name] = str_replace('{valid}', $headers['webhook-signature'], $value);
        }

        return new ServerRequest('POST', 'https://app.test/hooks', array_filter($headers, static fn (string $v): bool => $v !== ''), $body);
    }

    private static function verifier(): StandardWebhookVerifier
    {
        return new StandardWebhookVerifier([SignatureTest::SECRET]);
    }

    public function test_a_valid_signature_is_accepted_and_the_body_is_left_readable(): void
    {
        $request = self::request();

        self::verifier()->verify($request);

        self::assertSame(self::PAYLOAD, $request->getBody()->getContents());
    }

    /**
     * The official signing vector, as literal bytes, with a tolerance
     * wide enough to reach its 2021 timestamp.
     */
    public function test_the_official_vector_verifies(): void
    {
        $request = new ServerRequest('POST', 'https://app.test/hooks', [
            'webhook-id' => SignatureTest::MESSAGE_ID,
            'webhook-timestamp' => '1614265330',
            'webhook-signature' => 'v1,g0hM9SsE+OTPJTGt/tmIKtSyZlE3uFJELVlNIOLJ1OE=',
        ], '{"test": 2432232314}');

        new StandardWebhookVerifier([SignatureTest::SECRET], toleranceSeconds: time() - 1614265330 + 60)->verify($request);

        $this->expectException(InvalidWebhookSignature::class);
        new StandardWebhookVerifier([SignatureTest::SECRET], toleranceSeconds: time() - 1614265330 + 60)
            ->verify($request->withBody(\Nyholm\Psr7\Stream::create('{"test":2432232314}')));
    }

    public function test_the_body_is_read_from_the_start_even_after_a_previous_read(): void
    {
        $request = self::request();
        $request->getBody()->getContents();

        self::verifier()->verify($request);

        $this->addToAssertionCount(1);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function acceptedSignatureLists(): iterable
    {
        yield 'several, one valid' => ['v1,Ceo5qEr07ixe2NLpvHk3FH9bwy/WavXrAFQ/9tdO6mc= v2,Ceo5qEr07ixe2NLpvHk3FH9bwy/WavXrAFQ/9tdO6mc= {valid} v1,Ceo5qEr07ixe2NLpvHk3FH9bwy/WavXrAFQ/9tdO6mc='];
        yield 'entry without a comma first' => ['invalid {valid}'];
        yield 'malformed entries first' => ['v1, v1,,, {valid}'];
    }

    #[DataProvider('acceptedSignatureLists')]
    public function test_a_valid_signature_anywhere_in_the_list_is_accepted(string $list): void
    {
        self::verifier()->verify(self::request(overrides: ['webhook-signature' => $list]));

        $this->addToAssertionCount(1);
    }

    public function test_either_of_two_secrets_verifies(): void
    {
        $old = 'whsec_' . base64_encode(str_repeat("\x07", 32));
        $verifier = new StandardWebhookVerifier([$old, SignatureTest::SECRET]);
        $timestamp = time();
        $signedWithOld = Signature::sign(Signature::key($old), SignatureTest::MESSAGE_ID, $timestamp, self::PAYLOAD);

        $verifier->verify(self::request());
        $verifier->verify(self::request(timestamp: $timestamp, overrides: ['webhook-signature' => $signedWithOld]));

        $this->expectException(InvalidWebhookSignature::class);
        new StandardWebhookVerifier([$old])->verify(self::request());
    }

    /**
     * @return iterable<string, array{string, ?int, array<string, string>, string}>
     */
    public static function rejectedRequests(): iterable
    {
        yield 'wrong signature' => [self::PAYLOAD, null, ['webhook-signature' => 'v1,dawfeoifkpqwoekfpqoekf'], 'No v1 webhook signature'];
        yield 'modified body' => ['{"test": 2432232316}', null, [], 'No v1 webhook signature'];
        yield 'correct signature under another version' => [self::PAYLOAD, null, ['webhook-signature' => 'v2,{signature}'], 'No v1 webhook signature'];
        yield 'missing webhook-id' => [self::PAYLOAD, null, ['webhook-id' => ''], 'headers are required'];
        yield 'missing webhook-timestamp' => [self::PAYLOAD, null, ['webhook-timestamp' => ''], 'headers are required'];
        yield 'missing webhook-signature' => [self::PAYLOAD, null, ['webhook-signature' => ''], 'headers are required'];
        yield 'timestamp too old' => [self::PAYLOAD, time() - 301, [], 'outside the accepted tolerance'];
        // Providers run before the tests, so a future timestamp needs a margin
        // that the elapsed time cannot bring back inside the tolerance.
        yield 'timestamp too new' => [self::PAYLOAD, time() + 600, [], 'outside the accepted tolerance'];
        yield 'fractional timestamp' => [self::PAYLOAD, null, ['webhook-timestamp' => '161426533.0'], 'not a Unix timestamp'];
        yield 'negative timestamp' => [self::PAYLOAD, null, ['webhook-timestamp' => '-161426533'], 'not a Unix timestamp'];
    }

    /**
     * @param array<string, string> $overrides
     */
    #[DataProvider('rejectedRequests')]
    public function test_a_request_failing_any_check_is_rejected(string $body, ?int $timestamp, array $overrides, string $reason): void
    {
        $request = self::request($body, $timestamp, $overrides);

        if (($overrides['webhook-signature'] ?? '') === 'v2,{signature}') {
            $valid = Signature::sign(Signature::key(SignatureTest::SECRET), SignatureTest::MESSAGE_ID, $request->getHeaderLine('webhook-timestamp'), self::PAYLOAD);
            $request = $request->withHeader('webhook-signature', 'v2,' . substr($valid, 3));
        }

        $this->expectException(InvalidWebhookSignature::class);
        $this->expectExceptionMessage($reason);

        self::verifier()->verify($request);
    }

    public function test_a_configured_tolerance_replaces_the_default(): void
    {
        new StandardWebhookVerifier([SignatureTest::SECRET], toleranceSeconds: 10)->verify(self::request(timestamp: time() - 9));

        $this->expectException(InvalidWebhookSignature::class);
        new StandardWebhookVerifier([SignatureTest::SECRET], toleranceSeconds: 10)->verify(self::request(timestamp: time() - 12));
    }

    public function test_a_verifier_needs_valid_secrets(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new StandardWebhookVerifier([]);
    }
}
