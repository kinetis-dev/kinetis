<?php

declare(strict_types=1);

namespace Kinetis\Scheduler\Tests\Fixtures;

use Kinetis\Persistence\Contract\SqlLink;
use Kinetis\Persistence\Contract\SqlResult;
use Kinetis\Persistence\Contract\SqlTransaction;
use LogicException;

/**
 * kinetis_schedule_claims in memory, with the one property the scheduler
 * relies on: the (entry_id, slot_at) primary key, raised as a Postgres
 * unique violation. Writes become visible on commit only.
 *
 * @implements SqlLink<InMemoryClaimTransaction>
 */
final class InMemoryClaimLink implements SqlLink
{
    /** @var array<string, string> committed "entry_id|slot_at" => claimed_at */
    public array $claims = [];

    public int $commits = 0;

    public int $rollbacks = 0;

    /** Thrown by the INSERT, to prove a failure other than a unique violation propagates. */
    public ?\Throwable $failInsertWith = null;

    public function __construct(
        public readonly Journal $journal = new Journal(),
    ) {}

    #[\Override]
    public function query(string $sql): SqlResult
    {
        throw new LogicException('The scheduler runs every statement inside a transaction.');
    }

    #[\Override]
    public function execute(string $sql, array $params = []): SqlResult
    {
        throw new LogicException('The scheduler runs every statement inside a transaction.');
    }

    #[\Override]
    public function beginTransaction(): SqlTransaction
    {
        return new InMemoryClaimTransaction($this);
    }

    #[\Override]
    public function close(): void {}

    #[\Override]
    public function isClosed(): bool
    {
        return false;
    }
}
