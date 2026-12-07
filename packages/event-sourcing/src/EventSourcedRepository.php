<?php

declare(strict_types=1);

namespace Kinetis\EventSourcing;

use EventSauce\EventSourcing\AggregateRoot;
use EventSauce\EventSourcing\AggregateRootId;
use EventSauce\EventSourcing\AggregateRootRepository;
use EventSauce\EventSourcing\ClassNameInflector;
use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\MessageDecorator;
use EventSauce\EventSourcing\Serialization\MessageSerializer;
use Generator;
use Kinetis\DatabaseBridge\TransactionalEventDispatcher;
use Kinetis\Persistence\Contract\SqlLink;
use Kinetis\Persistence\Contract\SqlTransaction;
use Kinetis\Persistence\TransactionGuard;

/**
 * The aggregates of one class, retrieved and persisted on one link: the
 * connection pool or a caller's open transaction. Built per call by
 * {@see AggregateRepositories::for()}.
 *
 * persist() appends the aggregate's released events and dispatches each
 * event object through TransactionalEventDispatcher in the same
 * transaction. On the pool it runs both in a transaction of its own; on a
 * caller's transaction it never commits, rolls back or keeps it.
 *
 * @template T of AggregateRoot
 * @implements AggregateRootRepository<T>
 */
final readonly class EventSourcedRepository implements AggregateRootRepository
{
    private string $aggregateRootType;

    /**
     * @param class-string<T> $aggregateRootClass
     */
    public function __construct(
        private string $aggregateRootClass,
        private SqlLink $link,
        private MessageSerializer $serializer,
        private ClassNameInflector $inflector,
        private MessageDecorator $decorator,
        private TransactionGuard $guard,
        private TransactionalEventDispatcher $dispatcher,
    ) {
        $this->aggregateRootType = $inflector->classNameToType($aggregateRootClass);
    }

    /** @return T */
    #[\Override]
    public function retrieve(AggregateRootId $aggregateRootId): object
    {
        $className = $this->aggregateRootClass;

        return $className::reconstituteFromEvents($aggregateRootId, $this->events($aggregateRootId));
    }

    /** @param T $aggregateRoot */
    #[\Override]
    public function persist(object $aggregateRoot): void
    {
        $this->persistEvents(
            $aggregateRoot->aggregateRootId(),
            $aggregateRoot->aggregateRootVersion(),
            ...$aggregateRoot->releaseEvents(),
        );
    }

    /**
     * @param int $aggregateRootVersion the version counting $events, as an aggregate reports it after recording them
     */
    #[\Override]
    public function persistEvents(AggregateRootId $aggregateRootId, int $aggregateRootVersion, object ...$events): void
    {
        if ($events === []) {
            return;
        }

        $messages = $this->messages($aggregateRootId, $aggregateRootVersion, array_values($events));

        if ($this->link instanceof SqlTransaction) {
            $this->append($this->link, $messages);

            return;
        }

        $this->guard->transaction($this->link, function (SqlTransaction $transaction) use ($messages): void {
            $this->append($transaction, $messages);
        });
    }

    /**
     * Stamps each event as EventSauce's own repository does: the version at
     * the time it was recorded, the aggregate's id and type, then the
     * decorator's headers.
     *
     * @param list<object> $events
     * @return list<Message>
     */
    private function messages(AggregateRootId $id, int $aggregateRootVersion, array $events): array
    {
        $version = $aggregateRootVersion - count($events);
        $messages = [];

        foreach ($events as $event) {
            $messages[] = $this->decorator->decorate(new Message($event, [
                Header::AGGREGATE_ROOT_ID => $id,
                Header::AGGREGATE_ROOT_TYPE => $this->aggregateRootType,
                Header::AGGREGATE_ROOT_VERSION => ++$version,
            ]));
        }

        return $messages;
    }

    /** @param list<Message> $messages */
    private function append(SqlTransaction $transaction, array $messages): void
    {
        new SqlMessageRepository($transaction, $this->serializer, $this->aggregateRootType)->persist(...$messages);

        foreach ($messages as $message) {
            $this->dispatcher->dispatch($transaction, $message->payload());
        }
    }

    /** @return Generator<int, object, mixed, int> */
    private function events(AggregateRootId $id): Generator
    {
        $messages = new SqlMessageRepository($this->link, $this->serializer, $this->aggregateRootType)->retrieveAll($id);

        foreach ($messages as $message) {
            yield $message->payload();
        }

        return $messages->getReturn();
    }
}
