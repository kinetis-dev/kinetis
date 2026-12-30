<?php

declare(strict_types=1);

namespace Kinetis\Passkeys;

use Webauthn\CredentialRecord;

/**
 * One registered credential of one user. `$id` is the lowercase hex
 * SHA-256 of the credential ID: the key the store, rename() and delete()
 * use. `$record` is the library's credential record, holding the public
 * key, the signature counter and the backup flags.
 */
final readonly class Passkey
{
    public string $id;

    public function __construct(
        public string|int $userId,
        public string $name,
        public CredentialRecord $record,
        public int $createdAt,
        public ?int $lastUsedAt = null,
    ) {
        $this->id = self::idFor($record->publicKeyCredentialId);
    }

    /** The store key of a raw credential ID. */
    public static function idFor(string $credentialId): string
    {
        return \hash('sha256', $credentialId);
    }
}
