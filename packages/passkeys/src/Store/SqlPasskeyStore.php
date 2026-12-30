<?php

declare(strict_types=1);

namespace Kinetis\Passkeys\Store;

use InvalidArgumentException;
use Kinetis\Passkeys\Passkey;
use Kinetis\Passkeys\PasskeyName;
use Kinetis\Passkeys\PasskeyStoreInterface;
use Kinetis\Passkeys\WebauthnSerializer;
use Kinetis\Persistence\Contract\SqlLink;
use Kinetis\Persistence\Exception\QueryException;
use Symfony\Component\Serializer\SerializerInterface;
use UnexpectedValueException;
use Webauthn\CredentialRecord;

/**
 * Passkeys in the `kinetis_passkeys` table, one row per credential, over
 * the generic SqlLink contract with dialect-neutral SQL. The key is the
 * hex SHA-256 of the credential ID, which can be up to 1,023 bytes and
 * so cannot itself be an index key under MySQL's utf8mb4 limits. `record`
 * holds the library's JSON for the credential record; the times are Unix
 * seconds.
 *
 * `user_id` is text. A user ID read back that is a decimal integer in
 * canonical form (`42`, not `042`) is returned as an int, so an integer
 * ID registered as an int signs in as one.
 */
final readonly class SqlPasskeyStore implements PasskeyStoreInterface
{
    private const string TABLE = 'kinetis_passkeys';

    private const string COLUMNS = 'user_id, record, name, created_at, last_used_at';

    private SerializerInterface $serializer;

    public function __construct(private SqlLink $db)
    {
        $this->serializer = WebauthnSerializer::create();
    }

    #[\Override]
    public function find(string $credentialId): ?Passkey
    {
        $row = $this->db
            ->execute('SELECT ' . self::COLUMNS . ' FROM ' . self::TABLE . ' WHERE id = ?', [Passkey::idFor($credentialId)])
            ->fetchRow();

        return $row === null ? null : $this->passkey($row);
    }

    #[\Override]
    public function forUser(string|int $userId): array
    {
        $result = $this->db->execute(
            'SELECT ' . self::COLUMNS . ' FROM ' . self::TABLE . ' WHERE user_id = ? ORDER BY created_at, id',
            [(string) $userId],
        );

        $passkeys = [];

        while (($row = $result->fetchRow()) !== null) {
            $passkeys[] = $this->passkey($row);
        }

        return $passkeys;
    }

    #[\Override]
    public function add(Passkey $passkey): bool
    {
        $record = $passkey->record;

        try {
            $this->db->execute(
                'INSERT INTO ' . self::TABLE
                . ' (id, credential_id, user_id, user_handle, record, name, created_at, last_used_at)'
                . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $passkey->id,
                    self::base64Url($record->publicKeyCredentialId),
                    (string) $passkey->userId,
                    self::base64Url($record->userHandle),
                    $this->serializer->serialize($record, 'json'),
                    $passkey->name,
                    $passkey->createdAt,
                    $passkey->lastUsedAt,
                ],
            );
        } catch (QueryException $e) {
            if ($e->isUniqueViolation()) {
                return false;
            }

            throw $e;
        }

        return true;
    }

    #[\Override]
    public function updateUsage(string $id, CredentialRecord $record, int $usedAt): void
    {
        $this->db->execute(
            'UPDATE ' . self::TABLE . ' SET record = ?, last_used_at = ? WHERE id = ?',
            [$this->serializer->serialize($record, 'json'), $usedAt, $id],
        );
    }

    #[\Override]
    public function rename(string|int $userId, string $id, string $name): bool
    {
        if (!PasskeyName::isValid($name)) {
            throw new InvalidArgumentException('A passkey name must be 1 to ' . PasskeyName::MAX_LENGTH . ' characters of valid UTF-8.');
        }

        $updated = $this->db->execute(
            'UPDATE ' . self::TABLE . ' SET name = ? WHERE id = ? AND user_id = ?',
            [$name, $id, (string) $userId],
        )->getRowCount();

        if ($updated !== null && $updated > 0) {
            return true;
        }

        // MySQL counts changed rows, so renaming to the current name
        // reports zero; one existence check settles which it was.
        return $this->db
            ->execute('SELECT id FROM ' . self::TABLE . ' WHERE id = ? AND user_id = ?', [$id, (string) $userId])
            ->fetchRow() !== null;
    }

    #[\Override]
    public function delete(string|int $userId, string $id): bool
    {
        return ($this->db
            ->execute('DELETE FROM ' . self::TABLE . ' WHERE id = ? AND user_id = ?', [$id, (string) $userId])
            ->getRowCount() ?? 0) > 0;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function passkey(array $row): Passkey
    {
        $userId = $row['user_id'] ?? null;
        $record = $row['record'] ?? null;
        $name = $row['name'] ?? null;

        if (!\is_string($userId) || !\is_string($record) || !\is_string($name)) {
            throw new UnexpectedValueException('A ' . self::TABLE . ' row is missing user_id, record or name.');
        }

        return new Passkey(
            self::userId($userId),
            $name,
            $this->serializer->deserialize($record, CredentialRecord::class, 'json'),
            self::int($row['created_at'] ?? null),
            ($row['last_used_at'] ?? null) === null ? null : self::int($row['last_used_at']),
        );
    }

    private static function userId(string $stored): string|int
    {
        $int = \filter_var($stored, FILTER_VALIDATE_INT);

        return $int !== false && (string) $int === $stored ? $int : $stored;
    }

    private static function int(mixed $value): int
    {
        if (\is_int($value)) {
            return $value;
        }

        if (\is_string($value) && \preg_match('/^-?[0-9]+$/D', $value) === 1) {
            return (int) $value;
        }

        throw new UnexpectedValueException('A ' . self::TABLE . ' time column is not an integer.');
    }

    private static function base64Url(string $bytes): string
    {
        return \rtrim(\strtr(\base64_encode($bytes), '+/', '-_'), '=');
    }
}
