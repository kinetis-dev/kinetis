<?php

declare(strict_types=1);

namespace Kinetis\DatabaseBridge\Tests\Fixtures;

use Kinetis\DatabaseBridge\TransactionalListenerInvoker;
use Kinetis\Persistence\Contract\SqlTransaction;
use Throwable;

/** Answers enlist() with $enlists, or throws $failure, and records each call. */
final class ScriptedTransactionalInvoker implements TransactionalListenerInvoker
{
    public ?Throwable $failure = null;

    public function __construct(private readonly ParcelLog $log, private readonly bool $enlists) {}

    public function enlist(SqlTransaction $transaction, string $listenerClass, string $method, object $event): bool
    {
        $this->log->entries[] = "enlist:{$listenerClass}::{$method}";

        if ($this->failure !== null) {
            throw $this->failure;
        }

        return $this->enlists;
    }
}
