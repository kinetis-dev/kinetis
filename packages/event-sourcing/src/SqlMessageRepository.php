<?php

declare(strict_types=1);

namespace Kinetis\EventSourcing;

use EventSauce\EventSourcing\AggregateRootId;
use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\MessageRepository;
use EventSauce\EventSourcing\OffsetCursor;
use EventSauce\EventSourcing\PaginationCursor;
use EventSauce\EventSourcing\Serialization\MessageSerializer;
use EventSauce\EventSourcing\UnableToPersistMessages;
use EventSauce\EventSourcing\UnableToRetrieveMessages;
use Generator;
use InvalidArgumentException;
use JsonException;
use Kinetis\Persistence\Contract\SqlLink;
use Kinetis\Persistence\Exception\QueryException;

/**
 * The messages of one aggregate type in the kinetis_events table, read
 * and written on one link: the connection pool or an open transaction.
 * Constructed per use; it holds no state between calls.
 *
 * persist() appends every message in one INSERT. A version another writer
 * already holds is refused by the table's unique key and thrown as
 * {@see AggregateVersionConflict}; any other statement failure as
 * UnableToPersistMessages.
 *
 * SqlResult is fully buffered, so a stream is read in chunks of
 * {@see self::CHUNK} versions, each fetched when the previous one has been
 * consumed. paginate() walks the whole table, every aggregate type, in
 * insertion order: it is for rebuilding read models, not for following
 * live writes, since an auto-increment id is assigned before its
 * transaction commits.
 */
final readonly class SqlMessageRepository implements MessageRepository
{
    public const int CHUNK = 1000;

    /**
     * @param string $aggregateRootType the inflected aggregate class, as stored in aggregate_type
     */
    public function __construct(
        private SqlLink $link,
        private MessageSerializer $serializer,
        private string $aggregateRootType,
    ) {}

    #[\Override]
    public function persist(Message ...$messages): void
    {
        if ($messages === []) {
            return;
        }

        $params = [];

        foreach ($messages as $message) {
            $id = $message->aggregateRootId();

            if ($id === null) {
                throw UnableToPersistMessages::dueTo('A message carries no aggregate root id.');
            }

            try {
                $payload = json_encode($this->serializer->serializeMessage($message), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
            } catch (JsonException $e) {
                throw UnableToPersistMessages::dueTo($e->getMessage(), $e);
            }

            array_push($params, $this->aggregateRootType, $id->toString(), $message->aggregateVersion(), $payload);
        }

        $sql = 'INSERT INTO kinetis_events (aggregate_type, aggregate_root_id, version, payload) VALUES '
            . implode(', ', array_fill(0, count($messages), '(?, ?, ?, ?)'));

        try {
            $this->link->execute($sql, $params);
        } catch (QueryException $e) {
            throw $e->isUniqueViolation()
                ? AggregateVersionConflict::appending($this->aggregateRootType, $e)
                : UnableToPersistMessages::dueTo($e->getMessage(), $e);
        }
    }

    /** @return Generator<int, Message, mixed, int> */
    #[\Override]
    public function retrieveAll(AggregateRootId $id): Generator
    {
        return $this->retrieveAllAfterVersion($id, 0);
    }

    /** @return Generator<int, Message, mixed, int> */
    #[\Override]
    public function retrieveAllAfterVersion(AggregateRootId $id, int $aggregateRootVersion): Generator
    {
        $after = $aggregateRootVersion;
        $last = 0;

        do {
            $rows = $this->select(
                'SELECT version, payload FROM kinetis_events WHERE aggregate_type = ? AND aggregate_root_id = ? AND version > ? '
                . 'ORDER BY version LIMIT ' . self::CHUNK,
                [$this->aggregateRootType, $id->toString(), $after],
            );

            /** @var array{version: int|string, payload: string} $row */
            foreach ($rows as $row) {
                yield $this->message($row['payload']);
                $last = $after = (int) $row['version'];
            }
        } while (count($rows) === self::CHUNK);

        return $last;
    }

    /** @return Generator<int, Message, mixed, PaginationCursor> */
    #[\Override]
    public function paginate(PaginationCursor $cursor): Generator
    {
        if (!$cursor instanceof OffsetCursor) {
            throw new InvalidArgumentException('Paginate kinetis_events with an ' . OffsetCursor::class . ', whose offset is the last id read.');
        }

        $rows = $this->select(
            'SELECT id, payload FROM kinetis_events WHERE id > ? ORDER BY id LIMIT ' . $cursor->limit(),
            [$cursor->offset()],
        );
        $last = null;

        /** @var array{id: int|string, payload: string} $row */
        foreach ($rows as $row) {
            yield $this->message($row['payload']);
            $last = (int) $row['id'];
        }

        return $last === null ? $cursor : $cursor->withOffset($last);
    }

    /**
     * @param list<int|string> $params
     * @return list<array<string, mixed>>
     */
    private function select(string $sql, array $params): array
    {
        try {
            return iterator_to_array($this->link->execute($sql, $params), false);
        } catch (QueryException $e) {
            throw UnableToRetrieveMessages::dueTo($e->getMessage(), $e);
        }
    }

    private function message(string $payload): Message
    {
        try {
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw UnableToRetrieveMessages::dueTo($e->getMessage(), $e);
        }

        return $this->serializer->unserializePayload($decoded);
    }
}
