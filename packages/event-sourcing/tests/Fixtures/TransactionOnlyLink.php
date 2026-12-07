<?php

declare(strict_types=1);

namespace Kinetis\EventSourcing\Tests\Fixtures;

use Kinetis\Persistence\Contract\SqlLink;
use Kinetis\Persistence\Contract\SqlResult;
use Kinetis\Persistence\Contract\SqlTransaction;
use RuntimeException;

/** A pool that only begins the one recording transaction it was given. */
final readonly class TransactionOnlyLink implements SqlLink
{
    public function __construct(
        private RecordingSqlTransaction $transaction,
    ) {}

    #[\Override]
    public function query(string $sql): SqlResult
    {
        throw new RuntimeException('Nothing runs on the pool itself.');
    }

    #[\Override]
    public function execute(string $sql, array $params = []): SqlResult
    {
        throw new RuntimeException('Nothing runs on the pool itself.');
    }

    #[\Override]
    public function beginTransaction(): SqlTransaction
    {
        return $this->transaction;
    }

    #[\Override]
    public function close(): void {}

    #[\Override]
    public function isClosed(): bool
    {
        return false;
    }
}
