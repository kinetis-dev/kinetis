<?php

declare(strict_types=1);

namespace Kinetis\EventSourcing;

use EventSauce\EventSourcing\AggregateRoot;
use EventSauce\EventSourcing\ClassNameInflector;
use EventSauce\EventSourcing\MessageDecorator;
use EventSauce\EventSourcing\Serialization\MessageSerializer;
use Kinetis\DatabaseBridge\TransactionalEventDispatcher;
use Kinetis\Persistence\Contract\SqlLink;
use Kinetis\Persistence\Contract\SqlTransaction;
use Kinetis\Persistence\TransactionGuard;

/**
 * The request-scoped entry point to event-sourced aggregates. Each for()
 * call builds a repository over one link, so a repository never reads on
 * one connection and appends on another: a Fiber holding a transaction is
 * refused the pool on that client.
 */
final readonly class AggregateRepositories
{
    public function __construct(
        private SqlLink $link,
        private MessageSerializer $serializer,
        private ClassNameInflector $inflector,
        private MessageDecorator $decorator,
        private TransactionGuard $guard,
        private TransactionalEventDispatcher $dispatcher,
    ) {}

    /**
     * The repository for $class on the default connection pool, where
     * persist() runs its own transaction, or on $on, a transaction the
     * caller owns and ends.
     *
     * @template T of AggregateRoot
     * @param class-string<T> $class
     * @return EventSourcedRepository<T>
     */
    public function for(string $class, ?SqlTransaction $on = null): EventSourcedRepository
    {
        return new EventSourcedRepository(
            $class,
            $on ?? $this->link,
            $this->serializer,
            $this->inflector,
            $this->decorator,
            $this->guard,
            $this->dispatcher,
        );
    }
}
