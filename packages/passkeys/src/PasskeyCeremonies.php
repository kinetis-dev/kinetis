<?php

declare(strict_types=1);

namespace Kinetis\Passkeys;

use Kinetis\Session\Session;
use Psr\Log\LoggerInterface;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\SerializerInterface;
use Throwable;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\AuthenticatorAttestationResponseValidator;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\Exception\WebauthnException;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialParameters;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\PublicKeyCredentialRpEntity;
use Webauthn\PublicKeyCredentialUserEntity;

/**
 * Passkey registration and sign-in over web-auth/webauthn-lib. App-scoped
 * and request-neutral: every ceremony's state lives in the Session the
 * caller passes, under `_passkeys.registration` and `_passkeys.login`.
 *
 * The policy is fixed: user verification and a discoverable (resident)
 * credential are required, attestation is `none`, sign-in names no
 * allowed credentials, and the RP ID and origins are
 * {@see PasskeySettings}'. An options call stores its options with the
 * time it made them; the verifying call removes them before it checks
 * anything, so each challenge is answered at most once, and refuses
 * options older than the challenge TTL.
 *
 * register() and login() return null for every rejection and log one
 * debug line naming the reason; client input never makes them throw.
 * The library's validators keep their own NullLogger.
 */
final readonly class PasskeyCeremonies
{
    private const string REGISTRATION = '_passkeys.registration';

    private const string LOGIN = '_passkeys.login';

    private const int CHALLENGE_BYTES = 32;

    private const int USER_HANDLE_BYTES = 32;

    /** ES256 then RS256: what the library's default algorithm manager verifies. */
    private const array ALGORITHMS = [-7, -257];

    private SerializerInterface $serializer;

    private AuthenticatorAttestationResponseValidator $attestation;

    private AuthenticatorAssertionResponseValidator $assertion;

    public function __construct(
        private PasskeySettings $settings,
        private PasskeyStoreInterface $store,
        private LoggerInterface $logger,
    ) {
        $factory = new CeremonyStepManagerFactory();
        $factory->setAttestationStatementSupportManager(WebauthnSerializer::attestationSupport());
        $factory->setAllowedOrigins($settings->origins);

        $this->serializer = WebauthnSerializer::create();
        $this->attestation = AuthenticatorAttestationResponseValidator::create($factory->creationCeremony());
        $this->assertion = AuthenticatorAssertionResponseValidator::create($factory->requestCeremony());
    }

    /**
     * Starts registering a passkey for $userId, normally the signed-in
     * user. The user handle is 32 random bytes the first time and the
     * user's existing one afterwards, and the user's passkeys are
     * excluded so one authenticator is not registered twice.
     *
     * @return array<string, mixed> PublicKeyCredentialCreationOptionsJSON,
     *     for `startRegistration({ optionsJSON })`
     */
    public function registrationOptions(Session $session, string|int $userId, string $userName, string $displayName): array
    {
        $existing = $this->store->forUser($userId);
        $handle = $existing === [] ? \random_bytes(self::USER_HANDLE_BYTES) : $existing[0]->record->userHandle;

        $options = PublicKeyCredentialCreationOptions::create(
            PublicKeyCredentialRpEntity::create($this->settings->rpId),
            PublicKeyCredentialUserEntity::create($userName, $handle, $displayName),
            \random_bytes(self::CHALLENGE_BYTES),
            \array_map(PublicKeyCredentialParameters::createPk(...), self::ALGORITHMS),
            AuthenticatorSelectionCriteria::create(
                null,
                AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_REQUIRED,
                AuthenticatorSelectionCriteria::RESIDENT_KEY_REQUIREMENT_REQUIRED,
            ),
            PublicKeyCredentialCreationOptions::ATTESTATION_CONVEYANCE_PREFERENCE_NONE,
            \array_map(static fn (Passkey $passkey) => $passkey->record->getPublicKeyCredentialDescriptor(), $existing),
            $this->settings->challengeTtl * 1000,
        );

        $json = $this->encode($options);
        $session->set(self::REGISTRATION, ['options' => $json, 'userId' => $userId, 'at' => \time()]);

        /** @var array<string, mixed> $browser */
        $browser = \json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        // webauthn-lib 6 sends the RP ID as rp.name; browsers display it.
        $browser['rp'] = ['id' => $this->settings->rpId, 'name' => $this->settings->rpName];

        return $browser;
    }

    /**
     * Verifies the browser's registration response (the
     * RegistrationResponseJSON `startRegistration()` resolves to, decoded
     * or as JSON text) and stores the passkey under $name, 1 to 255
     * characters. Null when there are no current registration options,
     * they were made for another user, the name is invalid, the response
     * does not verify, or the credential is already registered.
     *
     * @param array<array-key, mixed>|string $response
     */
    public function register(Session $session, string|int $userId, array|string $response, string $name): ?Passkey
    {
        $pending = $this->pop($session, self::REGISTRATION);

        if ($pending === null) {
            return $this->reject('registration', 'no current registration options');
        }

        if (($pending['userId'] ?? null) !== $userId) {
            return $this->reject('registration', 'options were made for another user');
        }

        if (!PasskeyName::isValid($name)) {
            return $this->reject('registration', 'invalid passkey name');
        }

        try {
            $credential = $this->credential($response);

            if (!$credential->response instanceof AuthenticatorAttestationResponse) {
                return $this->reject('registration', 'not a registration response');
            }

            $options = $this->serializer->deserialize($pending['options'], PublicKeyCredentialCreationOptions::class, 'json');
            $record = $this->attestation->check($credential->response, $options, $this->settings->rpId);
        } catch (Throwable $e) {
            return $this->reject('registration', self::failure($e));
        }

        $passkey = new Passkey($userId, $name, $record, \time());

        if (!$this->store->add($passkey)) {
            return $this->reject('registration', 'credential already registered');
        }

        return $passkey;
    }

    /**
     * Starts a sign-in with any discoverable passkey for this RP.
     *
     * @return array<string, mixed> PublicKeyCredentialRequestOptionsJSON,
     *     for `startAuthentication({ optionsJSON })`
     */
    public function loginOptions(Session $session): array
    {
        $options = PublicKeyCredentialRequestOptions::create(
            \random_bytes(self::CHALLENGE_BYTES),
            $this->settings->rpId,
            [],
            PublicKeyCredentialRequestOptions::USER_VERIFICATION_REQUIREMENT_REQUIRED,
            $this->settings->challengeTtl * 1000,
        );

        $json = $this->encode($options);
        $session->set(self::LOGIN, ['options' => $json, 'at' => \time()]);

        /** @var array<string, mixed> */
        return \json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * Verifies the browser's authentication response (the
     * AuthenticationResponseJSON `startAuthentication()` resolves to) and
     * signs the session in with Session::signIn(). Returns the user ID,
     * or null when there are no current sign-in options, the credential
     * is unknown, its user handle does not match, or the assertion does
     * not verify (signature, challenge, origin, RP ID hash, user
     * verification, a counter that did not advance, or a changed
     * backup-eligibility flag).
     *
     * @param array<array-key, mixed>|string $response
     */
    public function login(Session $session, array|string $response): string|int|null
    {
        $pending = $this->pop($session, self::LOGIN);

        if ($pending === null) {
            return $this->reject('login', 'no current sign-in options');
        }

        try {
            $credential = $this->credential($response);
        } catch (Throwable $e) {
            return $this->reject('login', self::failure($e));
        }

        if (!$credential->response instanceof AuthenticatorAssertionResponse) {
            return $this->reject('login', 'not an authentication response');
        }

        $passkey = $this->store->find($credential->rawId);

        if ($passkey === null) {
            return $this->reject('login', 'unknown credential');
        }

        $handle = $credential->response->userHandle;

        if ($handle === null || !\hash_equals($passkey->record->userHandle, $handle)) {
            return $this->reject('login', 'user handle does not match the credential');
        }

        try {
            $options = $this->serializer->deserialize($pending['options'], PublicKeyCredentialRequestOptions::class, 'json');
            $record = $this->assertion->check($passkey->record, $credential->response, $options, $this->settings->rpId, null);
        } catch (Throwable $e) {
            return $this->reject('login', self::failure($e));
        }

        $this->store->updateUsage($passkey->id, $record, \time());
        $session->signIn($passkey->userId);

        return $passkey->userId;
    }

    /**
     * Removes the pending state whatever happens next, then returns it
     * unless it is malformed or older than the challenge TTL.
     *
     * @return ?array{options: string, userId?: mixed, at: int}
     */
    private function pop(Session $session, string $key): ?array
    {
        $pending = $session->get($key);
        $session->remove($key);

        if (!\is_array($pending) || !\is_string($pending['options'] ?? null) || !\is_int($pending['at'] ?? null)) {
            return null;
        }

        if (\time() - $pending['at'] > $this->settings->challengeTtl) {
            return null;
        }

        /** @var array{options: string, userId?: mixed, at: int} */
        return $pending;
    }

    /**
     * @param array<array-key, mixed>|string $response
     */
    private function credential(array|string $response): PublicKeyCredential
    {
        $json = \is_string($response) ? $response : \json_encode($response, JSON_THROW_ON_ERROR);

        return $this->serializer->deserialize($json, PublicKeyCredential::class, 'json');
    }

    private function encode(PublicKeyCredentialCreationOptions|PublicKeyCredentialRequestOptions $options): string
    {
        return $this->serializer->serialize($options, 'json', [AbstractObjectNormalizer::SKIP_NULL_VALUES => true]);
    }

    private function reject(string $ceremony, string $reason): null
    {
        $this->logger->debug('Passkey {ceremony} rejected: {reason}', ['ceremony' => $ceremony, 'reason' => $reason]);

        return null;
    }

    /**
     * The library's own message for its exceptions, which describe the
     * failed check; only the class for anything else, whose message may
     * quote the input.
     */
    private static function failure(Throwable $e): string
    {
        return $e instanceof WebauthnException
            ? 'verification failed: ' . $e->getMessage()
            : 'unreadable response (' . $e::class . ')';
    }
}
