<?php

declare(strict_types=1);

namespace Kinetis\Passkeys\Tests;

use Kinetis\Passkeys\Passkey;
use Kinetis\Passkeys\PasskeyCeremonies;
use Kinetis\Passkeys\PasskeySettings;
use Kinetis\Passkeys\Tests\Fixtures\InMemoryPasskeyStore;
use Kinetis\Passkeys\Tests\Fixtures\InMemorySessionStore;
use Kinetis\Passkeys\Tests\Fixtures\RecordingLogger;
use Kinetis\Passkeys\Tests\Fixtures\SoftwareAuthenticator;
use Kinetis\Session\Session;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;

final class PasskeyCeremoniesTest extends TestCase
{
    private const int USER = 42;

    private InMemoryPasskeyStore $store;

    private RecordingLogger $logger;

    private PasskeyCeremonies $ceremonies;

    private Session $session;

    #[\Override]
    protected function setUp(): void
    {
        $this->store = new InMemoryPasskeyStore();
        $this->logger = new RecordingLogger();
        $this->ceremonies = new PasskeyCeremonies(
            new PasskeySettings('example.com', ['https://example.com'], 'Example', 300),
            $this->store,
            $this->logger,
        );
        $this->session = new Session(new InMemorySessionStore(), null);
    }

    public function test_a_registered_passkey_signs_the_session_in(): void
    {
        $authenticator = new SoftwareAuthenticator();
        $passkey = $this->registerWith($authenticator);

        self::assertInstanceOf(Passkey::class, $passkey);
        self::assertSame(self::USER, $passkey->userId);
        self::assertSame('Laptop', $passkey->name);
        self::assertSame(Passkey::idFor($authenticator->credentialId), $passkey->id);
        self::assertTrue($passkey->record->backupEligible);
        self::assertNotNull($this->store->find($authenticator->credentialId));

        $userId = $this->ceremonies->login($this->session, $authenticator->login($this->ceremonies->loginOptions($this->session)));

        self::assertSame(self::USER, $userId);
        self::assertSame(self::USER, $this->session->userId());
        self::assertFalse($this->session->has('_passkeys.login'));

        $stored = $this->store->find($authenticator->credentialId);
        self::assertNotNull($stored);
        self::assertSame(1, $stored->record->counter);
        self::assertNotNull($stored->lastUsedAt);
        self::assertSame([], $this->logger->records);
    }

    public function test_a_response_may_arrive_as_json_text(): void
    {
        $authenticator = new SoftwareAuthenticator();
        $options = $this->ceremonies->registrationOptions($this->session, self::USER, 'alice', 'Alice');

        self::assertNotNull($this->ceremonies->register(
            $this->session,
            self::USER,
            \json_encode($authenticator->register($options), JSON_THROW_ON_ERROR),
            'Laptop',
        ));
    }

    public function test_registration_options_carry_the_fixed_policy(): void
    {
        $options = $this->ceremonies->registrationOptions($this->session, self::USER, 'alice', 'Alice');

        self::assertSame(['id' => 'example.com', 'name' => 'Example'], $options['rp']);
        self::assertSame('required', $options['authenticatorSelection']['userVerification']);
        self::assertSame('required', $options['authenticatorSelection']['residentKey']);
        self::assertSame('none', $options['attestation']);
        self::assertSame([-7, -257], \array_column($options['pubKeyCredParams'], 'alg'));
        self::assertSame(32, \strlen(SoftwareAuthenticator::decode($options['user']['id'])));
        self::assertSame(32, \strlen(SoftwareAuthenticator::decode($options['challenge'])));
        self::assertSame(300000, $options['timeout']);
        self::assertSame([], $options['excludeCredentials']);
    }

    public function test_a_second_passkey_reuses_the_user_handle_and_excludes_the_first(): void
    {
        $first = new SoftwareAuthenticator();
        $this->registerWith($first);

        $options = $this->ceremonies->registrationOptions($this->session, self::USER, 'alice', 'Alice');

        self::assertSame($first->userHandle, SoftwareAuthenticator::decode($options['user']['id']));
        self::assertSame([SoftwareAuthenticator::encode($first->credentialId)], \array_column($options['excludeCredentials'], 'id'));
    }

    public function test_login_options_name_no_credentials_and_require_user_verification(): void
    {
        $options = $this->ceremonies->loginOptions($this->session);

        self::assertSame('example.com', $options['rpId']);
        self::assertSame([], $options['allowCredentials']);
        self::assertSame('required', $options['userVerification']);
    }

    public function test_registration_from_another_origin_is_rejected(): void
    {
        $this->assertRegistrationRejected(['origin' => 'https://evil.example'], 'verification failed: Invalid origin. Not in the list of allowed origins.');
    }

    public function test_registration_for_another_rp_id_is_rejected(): void
    {
        $this->assertRegistrationRejected(['rpId' => 'evil.example'], 'verification failed: rpId hash mismatch.');
    }

    public function test_registration_without_user_verification_is_rejected(): void
    {
        $this->assertRegistrationRejected(['flags' => SoftwareAuthenticator::UP], 'verification failed: User authentication required.');
    }

    public function test_registration_answering_another_challenge_is_rejected(): void
    {
        $this->assertRegistrationRejected(['challenge' => SoftwareAuthenticator::encode(\random_bytes(32))], 'verification failed');
    }

    public function test_registration_options_made_for_another_user_are_refused(): void
    {
        $authenticator = new SoftwareAuthenticator();
        $options = $this->ceremonies->registrationOptions($this->session, self::USER, 'alice', 'Alice');

        self::assertNull($this->ceremonies->register($this->session, '42', $authenticator->register($options), 'Laptop'));
        self::assertSame(['options were made for another user'], $this->logger->reasons());
        self::assertFalse($this->session->has('_passkeys.registration'));
        self::assertSame([], $this->store->rows);
    }

    public function test_an_invalid_name_is_refused(): void
    {
        $authenticator = new SoftwareAuthenticator();
        $options = $this->ceremonies->registrationOptions($this->session, self::USER, 'alice', 'Alice');

        self::assertNull($this->ceremonies->register($this->session, self::USER, $authenticator->register($options), ''));
        self::assertSame(['invalid passkey name'], $this->logger->reasons());
    }

    public function test_registering_an_already_registered_credential_is_refused(): void
    {
        $authenticator = new SoftwareAuthenticator();
        $this->registerWith($authenticator);

        $options = $this->ceremonies->registrationOptions($this->session, self::USER, 'alice', 'Alice');

        self::assertNull($this->ceremonies->register($this->session, self::USER, $authenticator->register($options), 'Again'));
        self::assertSame(['credential already registered'], $this->logger->reasons());
        self::assertCount(1, $this->store->rows);
    }

    public function test_registration_options_answer_once(): void
    {
        $authenticator = new SoftwareAuthenticator();
        $options = $this->ceremonies->registrationOptions($this->session, self::USER, 'alice', 'Alice');
        $response = $authenticator->register($options);

        self::assertNotNull($this->ceremonies->register($this->session, self::USER, $response, 'Laptop'));
        $this->store->rows = [];
        self::assertNull($this->ceremonies->register($this->session, self::USER, $response, 'Laptop'));
        self::assertSame(['no current registration options'], $this->logger->reasons());
    }

    public function test_expired_registration_options_are_refused(): void
    {
        $authenticator = new SoftwareAuthenticator();
        $options = $this->ceremonies->registrationOptions($this->session, self::USER, 'alice', 'Alice');
        $this->age('_passkeys.registration', 301);

        self::assertNull($this->ceremonies->register($this->session, self::USER, $authenticator->register($options), 'Laptop'));
        self::assertSame(['no current registration options'], $this->logger->reasons());
    }

    public function test_registration_options_inside_the_ttl_are_accepted(): void
    {
        $authenticator = new SoftwareAuthenticator();
        $options = $this->ceremonies->registrationOptions($this->session, self::USER, 'alice', 'Alice');
        $this->age('_passkeys.registration', 299);

        self::assertNotNull($this->ceremonies->register($this->session, self::USER, $authenticator->register($options), 'Laptop'));
    }

    public function test_login_from_another_origin_is_rejected(): void
    {
        $this->assertLoginRejected(['origin' => 'https://evil.example'], 'verification failed: Invalid origin. Not in the list of allowed origins.');
    }

    public function test_login_for_another_rp_id_is_rejected(): void
    {
        $this->assertLoginRejected(['rpId' => 'evil.example'], 'verification failed: rpId hash mismatch.');
    }

    public function test_login_without_user_verification_is_rejected(): void
    {
        $this->assertLoginRejected(['flags' => SoftwareAuthenticator::UP | SoftwareAuthenticator::BE | SoftwareAuthenticator::BS], 'verification failed: User authentication required.');
    }

    public function test_login_answering_another_challenge_is_rejected(): void
    {
        $this->assertLoginRejected(['challenge' => SoftwareAuthenticator::encode(\random_bytes(32))], 'verification failed');
    }

    public function test_login_with_another_user_handle_is_rejected(): void
    {
        $this->assertLoginRejected(['userHandle' => \random_bytes(32)], 'user handle does not match the credential');
    }

    public function test_login_without_a_user_handle_is_rejected(): void
    {
        $this->assertLoginRejected(['userHandle' => null], 'user handle does not match the credential');
    }

    public function test_login_with_a_changed_backup_eligibility_flag_is_rejected(): void
    {
        $this->assertLoginRejected(
            ['flags' => SoftwareAuthenticator::UP | SoftwareAuthenticator::UV],
            'verification failed: The backup eligibility flag does not match the value recorded for the credential.',
        );
    }

    public function test_a_counter_that_goes_backwards_is_rejected(): void
    {
        $authenticator = new SoftwareAuthenticator();
        $this->registerWith($authenticator);
        self::assertSame(self::USER, $this->ceremonies->login($this->session, $authenticator->login($this->ceremonies->loginOptions($this->session), ['counter' => 5])));

        $this->session = new Session(new InMemorySessionStore(), null);
        $this->assertLoginRejectedWith($authenticator, ['counter' => 3], 'verification failed: Invalid counter.');

        $stored = $this->store->find($authenticator->credentialId);
        self::assertNotNull($stored);
        self::assertSame(5, $stored->record->counter);
    }

    public function test_an_unknown_credential_is_rejected(): void
    {
        $this->registerWith(new SoftwareAuthenticator());

        $this->assertLoginRejectedWith(new SoftwareAuthenticator(), [], 'unknown credential');
    }

    public function test_a_registration_response_is_not_a_login(): void
    {
        $authenticator = new SoftwareAuthenticator();
        $this->registerWith($authenticator);
        $this->ceremonies->loginOptions($this->session);

        self::assertNull($this->ceremonies->login(
            $this->session,
            $authenticator->register($this->ceremonies->registrationOptions(new Session(new InMemorySessionStore(), null), self::USER, 'a', 'A')),
        ));
        self::assertSame(['not an authentication response'], \array_slice($this->logger->reasons(), -1));
    }

    public function test_login_options_answer_once(): void
    {
        $authenticator = new SoftwareAuthenticator();
        $this->registerWith($authenticator);
        $response = $authenticator->login($this->ceremonies->loginOptions($this->session));

        self::assertSame(self::USER, $this->ceremonies->login($this->session, $response));
        self::assertNull($this->ceremonies->login($this->session, $response));
        self::assertSame(['no current sign-in options'], $this->logger->reasons());
    }

    public function test_a_rejected_login_still_spends_its_options(): void
    {
        $authenticator = new SoftwareAuthenticator();
        $this->registerWith($authenticator);
        $options = $this->ceremonies->loginOptions($this->session);

        self::assertNull($this->ceremonies->login($this->session, $authenticator->login($options, ['origin' => 'https://evil.example'])));
        self::assertNull($this->ceremonies->login($this->session, $authenticator->login($options)));
        self::assertSame('no current sign-in options', $this->logger->reasons()[1]);
        self::assertNull($this->session->userId());
    }

    public function test_expired_login_options_are_refused(): void
    {
        $authenticator = new SoftwareAuthenticator();
        $this->registerWith($authenticator);
        $options = $this->ceremonies->loginOptions($this->session);
        $this->age('_passkeys.login', 301);

        self::assertNull($this->ceremonies->login($this->session, $authenticator->login($options)));
        self::assertSame(['no current sign-in options'], $this->logger->reasons());
    }

    public function test_unreadable_input_is_a_rejection_not_an_exception(): void
    {
        $this->ceremonies->loginOptions($this->session);
        self::assertNull($this->ceremonies->login($this->session, '{not json'));

        $this->ceremonies->loginOptions($this->session);
        self::assertNull($this->ceremonies->login($this->session, ['id' => 7]));

        $this->ceremonies->registrationOptions($this->session, self::USER, 'alice', 'Alice');
        self::assertNull($this->ceremonies->register($this->session, self::USER, ['type' => 'public-key'], 'Laptop'));

        self::assertCount(3, $this->logger->records);
    }

    public function test_rejections_log_one_debug_line_without_credential_material(): void
    {
        $authenticator = new SoftwareAuthenticator();
        $this->registerWith($authenticator);
        $response = $authenticator->login($this->ceremonies->loginOptions($this->session), ['userHandle' => \random_bytes(32)]);

        $this->ceremonies->login($this->session, $response);

        self::assertCount(1, $this->logger->records);
        $record = $this->logger->records[0];
        self::assertSame(LogLevel::DEBUG, $record['level']);
        self::assertSame(['ceremony' => 'login', 'reason' => 'user handle does not match the credential'], $record['context']);
        $logged = \json_encode($record, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString($response['id'], $logged);
        self::assertStringNotContainsString($response['response']['signature'], $logged);
    }

    public function test_sign_in_clears_pending_registration_options(): void
    {
        $authenticator = new SoftwareAuthenticator();
        $this->registerWith($authenticator);
        $this->ceremonies->registrationOptions($this->session, self::USER, 'alice', 'Alice');

        $this->ceremonies->login($this->session, $authenticator->login($this->ceremonies->loginOptions($this->session)));

        self::assertFalse($this->session->has('_passkeys.registration'));
    }

    private function registerWith(SoftwareAuthenticator $authenticator): ?Passkey
    {
        $options = $this->ceremonies->registrationOptions($this->session, self::USER, 'alice', 'Alice');

        return $this->ceremonies->register($this->session, self::USER, $authenticator->register($options), 'Laptop');
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function assertRegistrationRejected(array $overrides, string $reason): void
    {
        $authenticator = new SoftwareAuthenticator();
        $options = $this->ceremonies->registrationOptions($this->session, self::USER, 'alice', 'Alice');

        self::assertNull($this->ceremonies->register($this->session, self::USER, $authenticator->register($options, $overrides), 'Laptop'));
        self::assertCount(1, $this->logger->records);
        self::assertStringStartsWith($reason, $this->logger->reasons()[0]);
        self::assertSame([], $this->store->rows);
        self::assertFalse($this->session->has('_passkeys.registration'));
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function assertLoginRejected(array $overrides, string $reason): void
    {
        $authenticator = new SoftwareAuthenticator();
        $this->registerWith($authenticator);

        $this->assertLoginRejectedWith($authenticator, $overrides, $reason);
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function assertLoginRejectedWith(SoftwareAuthenticator $authenticator, array $overrides, string $reason): void
    {
        $before = $this->store->rows;
        $response = $authenticator->login($this->ceremonies->loginOptions($this->session), $overrides);

        self::assertNull($this->ceremonies->login($this->session, $response));
        self::assertSame([$reason], \array_map(
            static fn (string $logged): string => \str_starts_with($logged, $reason) ? $reason : $logged,
            $this->logger->reasons(),
        ));
        self::assertNull($this->session->userId());
        self::assertFalse($this->session->has('_passkeys.login'));
        self::assertSame($before, $this->store->rows, 'a rejected login changes no stored passkey');
    }

    private function age(string $key, int $seconds): void
    {
        $pending = $this->session->get($key);
        self::assertIsArray($pending);
        $pending['at'] -= $seconds;
        $this->session->set($key, $pending);
    }
}
