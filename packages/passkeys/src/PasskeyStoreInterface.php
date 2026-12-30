<?php

declare(strict_types=1);

namespace Kinetis\Passkeys;

use Webauthn\CredentialRecord;

/**
 * Where passkeys live. {@see Store\SqlPasskeyStore} is the shipped
 * implementation; the package binds it unless the application binds its
 * own.
 */
interface PasskeyStoreInterface
{
    /** The passkey with this raw credential ID, or null. */
    public function find(string $credentialId): ?Passkey;

    /**
     * Oldest first.
     *
     * @return list<Passkey>
     */
    public function forUser(string|int $userId): array;

    /** False when a passkey with the same credential ID already exists. */
    public function add(Passkey $passkey): bool;

    /** Stores $record's new counter and backup flags and the time of use. */
    public function updateUsage(string $id, CredentialRecord $record, int $usedAt): void;

    /**
     * False when $userId has no passkey with this id.
     *
     * @throws \InvalidArgumentException when $name is not 1 to 255
     *     characters of valid UTF-8
     */
    public function rename(string|int $userId, string $id, string $name): bool;

    /** False when $userId has no passkey with this id. */
    public function delete(string|int $userId, string $id): bool;
}
