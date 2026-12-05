<?php

declare(strict_types=1);

namespace Kinetis\DatabaseBridge\Tests\Fixtures;

use Kinetis\Persistence\Contract\SqlResult;
use Kinetis\Persistence\Contract\SqlTransaction;
use Kinetis\Persistence\Exception\AfterCommitException;
use Kinetis\Persistence\Exception\TransactionException;
use LogicException;
use Throwable;

/**
 * A transaction keeping SqlTransaction's after-commit contract without a
 * database: commit() runs every callback in order and throws
 * AfterCommitException after them when one threw; rollback() drops them.
 */
final class CommittingSqlTransaction implements SqlTransaction
{
    /** @var list<callable(): void> */
    private array $afterCommit = [];

    private bool $active = true;

    public function afterCommit(callable $callback): void
    {
        if (!$this->active) {
            throw new TransactionException('The transaction is no longer open.');
        }

        $this->afterCommit[] = $callback;
    }

    public function pending(): int
    {
        return count($this->afterCommit);
    }

    public function commit(): void
    {
        [$callbacks, $this->afterCommit, $this->active] = [$this->afterCommit, [], false];
        [$first, $failures] = [null, 0];

        foreach ($callbacks as $callback) {
            try {
                $callback();
            } catch (Throwable $e) {
                $first ??= $e;
                $failures++;
            }
        }

        if ($first !== null) {
            throw new AfterCommitException($first, $failures);
        }
    }

    public function rollback(): void
    {
        [$this->afterCommit, $this->active] = [[], false];
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function query(string $sql): SqlResult
    {
        throw new LogicException('Not used in these tests.');
    }

    public function execute(string $sql, array $params = []): SqlResult
    {
        throw new LogicException('Not used in these tests.');
    }

    public function beginTransaction(): SqlTransaction
    {
        throw new LogicException('Not used in these tests.');
    }

    public function close(): void
    {
        $this->rollback();
    }

    public function isClosed(): bool
    {
        return !$this->active;
    }
}
