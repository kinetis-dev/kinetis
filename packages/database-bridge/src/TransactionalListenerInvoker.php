<?php

declare(strict_types=1);

namespace Kinetis\DatabaseBridge;

use Kinetis\Persistence\Contract\SqlTransaction;

/**
 * Places a queued listener's invocation inside a SQL transaction, so the
 * job commits or rolls back with the work that dispatched the event.
 * {@see TransactionalEventDispatcher} asks it first for every queued
 * listener and falls back to an after-commit push when it declines.
 *
 * kinetis/queue-sql implements it and binds it per request scope. Without
 * a binding, the dispatcher takes the after-commit path for every queued
 * listener.
 */
interface TransactionalListenerInvoker
{
    /**
     * Writes the invocation of $listenerClass::$method($event) on $transaction
     * and returns true, or writes nothing and returns false when it cannot
     * do so atomically: no queue writes to the transaction's database, or
     * either side's database is unknown. A failure while writing throws and
     * leaves the transaction's outcome to its owner.
     *
     * @param class-string $listenerClass
     */
    public function enlist(SqlTransaction $transaction, string $listenerClass, string $method, object $event): bool;
}
