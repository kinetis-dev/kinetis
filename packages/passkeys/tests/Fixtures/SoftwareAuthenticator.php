<?php

declare(strict_types=1);

namespace Kinetis\Passkeys\Tests\Fixtures;

use OpenSSLAsymmetricKey;
use RuntimeException;

/**
 * A platform authenticator in PHP: an ES256 key pair, `none` attestation,
 * and clientDataJSON and authenticatorData assembled byte by byte, so a
 * test controls every field a relying party checks.
 *
 * Overrides: `origin`, `rpId` (hashed into authenticatorData), `type`,
 * `challenge` (base64url), `flags`, `counter`, `userHandle` (raw bytes).
 */
final class SoftwareAuthenticator
{
    public const int UP = 0x01;

    public const int UV = 0x04;

    public const int BE = 0x08;

    public const int BS = 0x10;

    private const int AT = 0x40;

    public const int DEFAULT_FLAGS = self::UP | self::UV | self::BE | self::BS;

    public readonly string $credentialId;

    /** The raw user handle the last registration stored. */
    public ?string $userHandle = null;

    public int $counter = 0;

    private OpenSSLAsymmetricKey $key;

    public function __construct(
        private readonly string $rpId = 'example.com',
        private readonly string $origin = 'https://example.com',
        ?string $credentialId = null,
    ) {
        $key = \openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);

        if ($key === false) {
            throw new RuntimeException('openssl_pkey_new() failed.');
        }

        $this->key = $key;
        $this->credentialId = $credentialId ?? \random_bytes(32);
    }

    /**
     * @param array<string, mixed> $options PublicKeyCredentialCreationOptionsJSON
     * @param array<string, mixed> $overrides
     * @return array<string, mixed> RegistrationResponseJSON
     */
    public function register(array $options, array $overrides = []): array
    {
        /** @var array{challenge: string, user: array{id: string}} $options */
        $this->userHandle = self::decode($options['user']['id']);
        $clientData = $this->clientData('webauthn.create', $options['challenge'], $overrides);

        $authData = $this->authenticatorData(
            ((int) ($overrides['flags'] ?? self::DEFAULT_FLAGS)) | self::AT,
            (int) ($overrides['counter'] ?? 0),
            $overrides,
        )
            . \str_repeat("\0", 16)
            . \pack('n', \strlen($this->credentialId))
            . $this->credentialId
            . $this->coseKey();

        $attestationObject = Cbor::map([
            [Cbor::text('fmt'), Cbor::text('none')],
            [Cbor::text('attStmt'), Cbor::map([])],
            [Cbor::text('authData'), Cbor::bytes($authData)],
        ]);

        return [
            'id' => self::encode($this->credentialId),
            'rawId' => self::encode($this->credentialId),
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => self::encode($clientData),
                'attestationObject' => self::encode($attestationObject),
                'transports' => ['internal'],
            ],
            'clientExtensionResults' => [],
            'authenticatorAttachment' => 'platform',
        ];
    }

    /**
     * Signs in; the counter advances by one unless `counter` overrides it.
     *
     * @param array<string, mixed> $options PublicKeyCredentialRequestOptionsJSON
     * @param array<string, mixed> $overrides
     * @return array<string, mixed> AuthenticationResponseJSON
     */
    public function login(array $options, array $overrides = []): array
    {
        /** @var array{challenge: string} $options */
        $this->counter = (int) ($overrides['counter'] ?? $this->counter + 1);
        $clientData = $this->clientData('webauthn.get', $options['challenge'], $overrides);
        $authData = $this->authenticatorData((int) ($overrides['flags'] ?? self::DEFAULT_FLAGS), $this->counter, $overrides);

        if (!\openssl_sign($authData . \hash('sha256', $clientData, true), $signature, $this->key, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('openssl_sign() failed.');
        }

        $userHandle = \array_key_exists('userHandle', $overrides) ? $overrides['userHandle'] : $this->userHandle;

        return [
            'id' => self::encode($this->credentialId),
            'rawId' => self::encode($this->credentialId),
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => self::encode($clientData),
                'authenticatorData' => self::encode($authData),
                'signature' => self::encode($signature),
                'userHandle' => \is_string($userHandle) ? self::encode($userHandle) : null,
            ],
            'clientExtensionResults' => [],
            'authenticatorAttachment' => 'platform',
        ];
    }

    public static function encode(string $bytes): string
    {
        return \rtrim(\strtr(\base64_encode($bytes), '+/', '-_'), '=');
    }

    public static function decode(string $base64Url): string
    {
        $bytes = \base64_decode(\strtr($base64Url, '-_', '+/'), true);

        if ($bytes === false) {
            throw new RuntimeException('Not base64url.');
        }

        return $bytes;
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function clientData(string $type, string $challenge, array $overrides): string
    {
        return \json_encode([
            'type' => $overrides['type'] ?? $type,
            'challenge' => $overrides['challenge'] ?? $challenge,
            'origin' => $overrides['origin'] ?? $this->origin,
            'crossOrigin' => false,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function authenticatorData(int $flags, int $counter, array $overrides): string
    {
        $rpId = \is_string($overrides['rpId'] ?? null) ? $overrides['rpId'] : $this->rpId;

        return \hash('sha256', $rpId, true) . \chr($flags) . \pack('N', $counter);
    }

    /** The EC2 P-256 public key as a COSE_Key: kty 2, alg -7, crv 1, x, y. */
    private function coseKey(): string
    {
        $details = \openssl_pkey_get_details($this->key);

        if ($details === false || !\is_array($details['ec'] ?? null)) {
            throw new RuntimeException('openssl_pkey_get_details() failed.');
        }

        /** @var array{x: string, y: string} $ec */
        $ec = $details['ec'];

        return Cbor::map([
            [Cbor::int(1), Cbor::int(2)],
            [Cbor::int(3), Cbor::int(-7)],
            [Cbor::int(-1), Cbor::int(1)],
            [Cbor::int(-2), Cbor::bytes(\str_pad($ec['x'], 32, "\0", STR_PAD_LEFT))],
            [Cbor::int(-3), Cbor::bytes(\str_pad($ec['y'], 32, "\0", STR_PAD_LEFT))],
        ]);
    }
}
