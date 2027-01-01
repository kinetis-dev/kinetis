<?php

declare(strict_types=1);

namespace Kinetis\Neuron\Durable;

use Kinetis\Persistence\Contract\MysqlLink;
use Kinetis\Persistence\Contract\PostgresLink;
use NeuronAI\Chat\History\MessageStoreInterface;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Exceptions\ChatHistoryException;

/**
 * Neuron chat history in the `kinetis_neuron_messages` table, over a
 * non-blocking link. Application-scoped: every call names its thread.
 *
 * One row per message. The auto-increment `seq` fixes the order of a
 * thread; a unique (thread hash, message ID) makes append() skip a
 * message the thread already holds, so a step that runs again after a
 * crash, and appends the messages it wrote before the crash once more,
 * leaves each message once, at its first position. Archived messages keep
 * their rows.
 *
 * Messages are encoded with the AllowListSerializer and stored as base64
 * text, like workflow records.
 */
final readonly class SqlMessageStore implements MessageStoreInterface
{
    public const int MAX_ID_CHARACTERS = 255;

    private const string TABLE = 'kinetis_neuron_messages';

    private const string SELECT_MESSAGES = 'SELECT thread_id, message FROM ' . self::TABLE;

    public function __construct(
        private MysqlLink|PostgresLink $link,
        private AllowListSerializer $serializer,
    ) {}

    #[\Override]
    public function loadActive(string $threadId): array
    {
        return $this->messages(
            $threadId,
            $this->link->execute(
                self::SELECT_MESSAGES . ' WHERE thread_hash = ? AND archived = 0 ORDER BY seq',
                [$this->hash($threadId)],
            ),
        );
    }

    #[\Override]
    public function loadAll(string $threadId, ?int $limit = null, ?string $before = null): array
    {
        $hash = $this->hash($threadId);

        if ($limit !== null && $limit <= 0) {
            return [];
        }

        $where = 'thread_hash = ?';
        $params = [$hash];

        if ($before !== null) {
            // An unknown cursor compares with NULL and selects nothing.
            $where .= ' AND seq < (SELECT seq FROM ' . self::TABLE . ' WHERE thread_hash = ? AND message_id = ?)';
            $params = [$hash, $hash, $before];
        }

        if ($limit === null) {
            return $this->messages(
                $threadId,
                $this->link->execute(self::SELECT_MESSAGES . " WHERE {$where} ORDER BY seq", $params),
            );
        }

        // The newest $limit before the cursor, returned oldest first.
        return array_reverse($this->messages(
            $threadId,
            $this->link->execute(
                self::SELECT_MESSAGES . " WHERE {$where} ORDER BY seq DESC LIMIT {$limit}",
                $params,
            ),
        ));
    }

    #[\Override]
    public function append(string $threadId, Message $message): void
    {
        $id = $message->getId();
        $this->assertId($id, 'message ID');
        $encoded = base64_encode($this->serializer->serialize($message));

        if (\strlen($encoded) > SqlPersistence::MAX_ENCODED_VALUE_BYTES) {
            throw new ChatHistoryException(
                "Message '{$id}' encodes past the " . SqlPersistence::MAX_ENCODED_VALUE_BYTES . '-byte message column of ' . self::TABLE . '.',
            );
        }

        $this->link->execute(
            'INSERT INTO ' . self::TABLE . ' (thread_hash, thread_id, message_id, archived, message) VALUES (?, ?, ?, 0, ?)'
            . ($this->link instanceof PostgresLink
                ? ' ON CONFLICT (thread_hash, message_id) DO NOTHING'
                // Not INSERT IGNORE, which also turns a too-long value into a warning.
                : ' ON DUPLICATE KEY UPDATE message_id = message_id'),
            [$this->hash($threadId), $threadId, $id, $encoded],
        );
    }

    #[\Override]
    public function archive(string $threadId, int $count): void
    {
        $hash = $this->hash($threadId);

        if ($count <= 0) {
            return;
        }

        // MySQL refuses LIMIT inside an IN subquery, so the oldest are read first.
        $seqs = [];
        /** @var array{seq: int|string} $row */
        foreach ($this->link->execute(
            'SELECT seq FROM ' . self::TABLE . " WHERE thread_hash = ? AND archived = 0 ORDER BY seq LIMIT {$count}",
            [$hash],
        ) as $row) {
            $seqs[] = (int) $row['seq'];
        }

        if ($seqs === []) {
            return;
        }

        $this->link->execute(
            'UPDATE ' . self::TABLE . ' SET archived = 1 WHERE thread_hash = ? AND seq IN (' . implode(', ', $seqs) . ')',
            [$hash],
        );
    }

    #[\Override]
    public function clear(string $threadId): void
    {
        $this->link->execute('DELETE FROM ' . self::TABLE . ' WHERE thread_hash = ?', [$this->hash($threadId)]);
    }

    /**
     * @param iterable<array<string, mixed>> $rows
     * @return list<Message>
     */
    private function messages(string $threadId, iterable $rows): array
    {
        $messages = [];
        foreach ($rows as $row) {
            if (($row['thread_id'] ?? null) !== $threadId) {
                throw new ChatHistoryException("Thread '{$threadId}' shares its hash with another thread in " . self::TABLE . '.');
            }

            $stored = $row['message'] ?? null;
            $decoded = \is_string($stored) ? base64_decode($stored, true) : false;
            $message = $decoded === false ? null : $this->serializer->unserialize($decoded);

            if (!$message instanceof Message) {
                throw new ChatHistoryException("A message of thread '{$threadId}' in " . self::TABLE . ' is not a stored Neuron message.');
            }

            $messages[] = $message;
        }

        return $messages;
    }

    private function hash(string $threadId): string
    {
        $this->assertId($threadId, 'thread ID');

        return hash('sha256', $threadId);
    }

    private function assertId(string $id, string $what): void
    {
        if ($id === '' || !mb_check_encoding($id, 'UTF-8') || mb_strlen($id, 'UTF-8') > self::MAX_ID_CHARACTERS) {
            throw new ChatHistoryException("A {$what} for " . self::TABLE . ' must be 1 to ' . self::MAX_ID_CHARACTERS . ' UTF-8 characters.');
        }
    }
}
