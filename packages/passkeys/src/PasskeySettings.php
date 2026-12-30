<?php

declare(strict_types=1);

namespace Kinetis\Passkeys;

use InvalidArgumentException;
use Kinetis\Config\Config;

/**
 * The relying party a process runs ceremonies for, validated once at boot.
 *
 * Every origin is an exact `scheme://host[:port]` whose host is the RP ID
 * or a subdomain of it, as WebAuthn requires of a page that may use that
 * RP ID. Origins are https, except `http://localhost[:port]` when the RP
 * ID is `localhost`, which browsers treat as a secure context.
 */
final readonly class PasskeySettings
{
    private const string HOST = '[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)*';

    public string $rpName;

    /** @var non-empty-list<string> */
    public array $origins;

    /** @var positive-int seconds an options response stays usable */
    public int $challengeTtl;

    /**
     * @param list<string> $origins
     * @throws InvalidArgumentException for an RP ID that is not a lowercase
     *     host name, an origin outside the rules above, or a TTL below 1
     */
    public function __construct(
        public string $rpId,
        array $origins,
        ?string $rpName = null,
        int $challengeTtl = 300,
    ) {
        if (\preg_match('/^' . self::HOST . '$/D', $rpId) !== 1) {
            throw new InvalidArgumentException("PASSKEY_RP_ID must be a lowercase host name such as example.com, got \"{$rpId}\".");
        }

        if ($origins === []) {
            throw new InvalidArgumentException('PASSKEY_ORIGINS must list at least one origin, such as https://' . $rpId . '.');
        }

        foreach ($origins as $origin) {
            self::assertOrigin($origin, $rpId);
        }

        if ($challengeTtl < 1) {
            throw new InvalidArgumentException("PASSKEY_CHALLENGE_TTL must be a positive number of seconds, got {$challengeTtl}.");
        }

        $this->origins = $origins;
        $this->challengeTtl = $challengeTtl;
        $this->rpName = $rpName ?? $rpId;
    }

    /**
     * Null when `PASSKEY_RP_ID` is unset or empty: the package is inert.
     *
     * @throws InvalidArgumentException naming the variable at fault
     */
    public static function fromConfig(Config $config): ?self
    {
        $rpId = $config->string('PASSKEY_RP_ID', '');

        if ($rpId === '') {
            return null;
        }

        $origins = [];

        foreach (\explode(',', $config->string('PASSKEY_ORIGINS', '')) as $entry) {
            $entry = \trim($entry);

            if ($entry !== '') {
                $origins[] = $entry;
            }
        }

        $rpName = $config->string('PASSKEY_RP_NAME', '');

        return new self(
            $rpId,
            $origins,
            $rpName === '' ? null : $rpName,
            $config->int('PASSKEY_CHALLENGE_TTL', 300),
        );
    }

    private static function assertOrigin(string $origin, string $rpId): void
    {
        $matched = \preg_match('#^(https?)://(' . self::HOST . ')(?::([1-9][0-9]{0,4}))?$#D', $origin, $match) === 1;

        if (!$matched || (int) ($match[3] ?? 0) > 65535) {
            throw new InvalidArgumentException(
                "PASSKEY_ORIGINS entry \"{$origin}\" is not an exact origin: a lowercase scheme://host[:port] with no path.",
            );
        }

        $scheme = $match[1];
        $host = $match[2];

        if ($host !== $rpId && !\str_ends_with($host, '.' . $rpId)) {
            throw new InvalidArgumentException(
                "PASSKEY_ORIGINS entry \"{$origin}\" is not on PASSKEY_RP_ID \"{$rpId}\" or one of its subdomains.",
            );
        }

        if ($scheme === 'http' && !($rpId === 'localhost' && $host === 'localhost')) {
            throw new InvalidArgumentException(
                "PASSKEY_ORIGINS entry \"{$origin}\" must be https; http is accepted only for localhost when PASSKEY_RP_ID is localhost.",
            );
        }
    }
}
