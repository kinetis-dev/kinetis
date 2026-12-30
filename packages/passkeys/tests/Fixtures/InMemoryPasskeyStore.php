<?php

declare(strict_types=1);

namespace Kinetis\Passkeys\Tests\Fixtures;

use Kinetis\Passkeys\Passkey;
use Kinetis\Passkeys\PasskeyStoreInterface;
use Kinetis\Passkeys\WebauthnSerializer;
use Symfony\Component\Serializer\SerializerInterface;
use Webauthn\CredentialRecord;

/**
 * Keeps each record as the library's JSON, as the SQL store does, so a
 * ceremony that mutates a record it read changes nothing stored unless
 * it calls updateUsage().
 */
final class InMemoryPasskeyStore implements PasskeyStoreInterface
{
    /** @var array<string, array{userId: string|int, name: string, record: string, createdAt: int, lastUsedAt: ?int}> */
    public array $rows = [];

    private SerializerInterface $serializer;

    public function __construct()
    {
        $this->serializer = WebauthnSerializer::create();
    }

    #[\Override]
    public function find(string $credentialId): ?Passkey
    {
        $id = Passkey::idFor($credentialId);

        return isset($this->rows[$id]) ? $this->passkey($this->rows[$id]) : null;
    }

    #[\Override]
    public function forUser(string|int $userId): array
    {
        $passkeys = [];

        foreach ($this->rows as $row) {
            if ($row['userId'] === $userId) {
                $passkeys[] = $this->passkey($row);
            }
        }

        return $passkeys;
    }

    #[\Override]
    public function add(Passkey $passkey): bool
    {
        if (isset($this->rows[$passkey->id])) {
            return false;
        }

        $this->rows[$passkey->id] = [
            'userId' => $passkey->userId,
            'name' => $passkey->name,
            'record' => $this->serializer->serialize($passkey->record, 'json'),
            'createdAt' => $passkey->createdAt,
            'lastUsedAt' => $passkey->lastUsedAt,
        ];

        return true;
    }

    #[\Override]
    public function updateUsage(string $id, CredentialRecord $record, int $usedAt): void
    {
        $this->rows[$id]['record'] = $this->serializer->serialize($record, 'json');
        $this->rows[$id]['lastUsedAt'] = $usedAt;
    }

    #[\Override]
    public function rename(string|int $userId, string $id, string $name): bool
    {
        if (($this->rows[$id]['userId'] ?? null) !== $userId) {
            return false;
        }

        $this->rows[$id]['name'] = $name;

        return true;
    }

    #[\Override]
    public function delete(string|int $userId, string $id): bool
    {
        if (($this->rows[$id]['userId'] ?? null) !== $userId) {
            return false;
        }

        unset($this->rows[$id]);

        return true;
    }

    /**
     * @param array{userId: string|int, name: string, record: string, createdAt: int, lastUsedAt: ?int} $row
     */
    private function passkey(array $row): Passkey
    {
        return new Passkey(
            $row['userId'],
            $row['name'],
            $this->serializer->deserialize($row['record'], CredentialRecord::class, 'json'),
            $row['createdAt'],
            $row['lastUsedAt'],
        );
    }
}
