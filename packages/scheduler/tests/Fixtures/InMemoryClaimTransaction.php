<?php

declare(strict_types=1);

namespace Kinetis\Scheduler\Tests\Fixtures;

use Kinetis\Persistence\Contract\SqlResult;
use Kinetis\Persistence\Contract\SqlTransaction;
use Kinetis\Persistence\Driver\BufferedSqlResult;
use Kinetis\Persistence\Exception\QueryException;
use LogicException;

/**
 * One transaction on {@see InMemoryClaimLink}: an INSERT that collides
 * with a committed or buffered claim throws the unique violation, and
 * nothing reaches the link until commit().
 */
final class InMemoryClaimTransaction implements SqlTransaction
{
    /** @var list<callable(): void> registered, never run: this fixture models no commit outcome */
    public array $afterCommit = [];

    /** @var array<string, string> */
    private array $inserted = [];

    /** @var list<array{string, string}> entry id, cutoff */
    private array $deletes = [];

    private bool $active = true;

    public function __construct(
        private readonly InMemoryClaimLink $link,
    ) {}

    #[\Override]
    public function query(string $sql): SqlResult
    {
        throw new LogicException('Unexpected unparameterized statement: ' . $sql);
    }

    #[\Override]
    public function execute(string $sql, array $params = []): SqlResult
    {
        if (str_starts_with($sql, 'INSERT INTO kinetis_schedule_claims ')) {
            [$entryId, $slotAt, $claimedAt] = $params;
            $key = "{$entryId}|{$slotAt}";
            $this->link->journal->record("insert {$slotAt}");

            if ($this->link->failInsertWith !== null) {
                throw $this->link->failInsertWith;
            }

            if (isset($this->link->claims[$key]) || isset($this->inserted[$key])) {
                throw new QueryException('duplicate key value violates unique constraint', $sql, null, 0, '23505');
            }

            $this->inserted[$key] = (string) $claimedAt;

            return new BufferedSqlResult([], 1, null);
        }

        if (str_starts_with($sql, 'DELETE FROM kinetis_schedule_claims ')) {
            [$entryId, $cutoff] = $params;
            $this->link->journal->record("delete before {$cutoff}");
            $this->deletes[] = [(string) $entryId, (string) $cutoff];

            return new BufferedSqlResult([], 0, null);
        }

        throw new LogicException('Unexpected statement: ' . $sql);
    }

    #[\Override]
    public function beginTransaction(): SqlTransaction
    {
        throw new LogicException('Nested transactions are not used.');
    }

    #[\Override]
    public function commit(): void
    {
        $this->active = false;

        foreach ($this->deletes as [$entryId, $cutoff]) {
            foreach (array_keys($this->link->claims) as $key) {
                [$claimEntry, $slotAt] = explode('|', $key);

                if ($claimEntry === $entryId && $slotAt < $cutoff) {
                    unset($this->link->claims[$key]);
                }
            }
        }

        $this->link->claims = [...$this->link->claims, ...$this->inserted];
        $this->link->commits++;
        $this->link->journal->record('commit');
    }

    #[\Override]
    public function rollback(): void
    {
        if (!$this->active) {
            return;
        }

        $this->active = false;
        $this->link->rollbacks++;
        $this->link->journal->record('rollback');
    }

    #[\Override]
    public function afterCommit(callable $callback): void
    {
        $this->afterCommit[] = $callback;
    }

    #[\Override]
    public function isActive(): bool
    {
        return $this->active;
    }

    #[\Override]
    public function close(): void
    {
        $this->rollback();
    }

    #[\Override]
    public function isClosed(): bool
    {
        return !$this->active;
    }
}
