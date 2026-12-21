<?php

declare(strict_types=1);

namespace Kinetis\Orm;

use Fiber;
use Kinetis\Orm\Exception\InvalidEntityStateException;
use Kinetis\Persistence\Contract\ExecutesBatches;
use Kinetis\Persistence\Contract\MysqlTransaction;
use Kinetis\Persistence\Contract\PostgresTransaction;
use Kinetis\Persistence\Contract\ReportsDatabaseIdentity;
use Kinetis\Persistence\Contract\SqlResult;
use Kinetis\Persistence\Contract\SqlTransaction;
use Kinetis\Persistence\Exception\TransactionException;

use function Kinetis\Persistence\executeAll;

/**
 * The transaction of one OrmFactory::transaction() session, passed as the
 * callback's second argument so code that takes a SqlTransaction, such as
 * kinetis/queue-sql's SqlQueue::pushOn(), runs its statements inside the
 * session.
 *
 * query() and execute() run on the session's transaction, and isActive()
 * and isClosed() report it; the wrapped transaction refuses another Fiber
 * and a statement after the session ended. commit(), rollback(), close()
 * and beginTransaction() throw without reaching it: the session alone ends
 * its transaction, and sessions do not nest.
 *
 * It carries no dialect marker (it is neither a MysqlLink nor a
 * PostgresLink), so kinetis/query-builder cannot target it.
 * EntityManager::builder() is the query builder on the session's
 * transaction. executeAll() hands the batch to
 * \Kinetis\Persistence\executeAll() on the session's transaction, which
 * has the marker, so one statement refused by the parameter check refuses
 * the whole batch before any of it runs.
 *
 * afterCommit() registers on a list the session owns, not on its
 * transaction: the session runs it once COMMIT returned and the flushed
 * work was applied, so a callback sees generated identifiers and new
 * versions. It is accepted from the Fiber that began the session while
 * the session's transaction is active, after a sealing flush too, and the
 * list is dropped when the session ends any other way. The package
 * README's "Transaction sessions" states the contract.
 *
 * databaseIdentity() is the session's transaction's own. Every
 * kinetis/persistence driver transaction reports one; over a link whose
 * transactions do not, it throws rather than name a database it cannot
 * know.
 *
 * @implements SqlTransaction<never>
 */
final class SessionTransaction implements SqlTransaction, ExecutesBatches, ReportsDatabaseIdentity
{
    /** @var Fiber<mixed, mixed, mixed, mixed>|null */
    private readonly ?Fiber $owner;

    /** @var list<callable(): void> */
    private array $afterCommit = [];

    private function __construct(private readonly MysqlTransaction|PostgresTransaction $transaction)
    {
        $this->owner = Fiber::getCurrent();
    }

    /**
     * @internal OrmFactory::transaction() wraps the transaction each
     *           session begins.
     */
    public static function of(MysqlTransaction|PostgresTransaction $transaction): self
    {
        return new self($transaction);
    }

    #[\Override]
    public function query(string $sql): SqlResult
    {
        return $this->transaction->query($sql);
    }

    #[\Override]
    public function execute(string $sql, array $params = []): SqlResult
    {
        return $this->transaction->execute($sql, $params);
    }

    #[\Override]
    public function executeAll(array $statements): array
    {
        return executeAll($this->transaction, $statements);
    }

    #[\Override]
    public function isActive(): bool
    {
        return $this->transaction->isActive();
    }

    #[\Override]
    public function isClosed(): bool
    {
        return $this->transaction->isClosed();
    }

    /** @throws TransactionException from another Fiber, or once the session's transaction ended */
    #[\Override]
    public function afterCommit(callable $callback): void
    {
        if (Fiber::getCurrent() !== $this->owner) {
            throw new TransactionException(
                'A session\'s after-commit callback may only be registered from the Fiber that began the session.',
            );
        }

        if (!$this->transaction->isActive()) {
            throw new TransactionException(
                'The session\'s transaction is no longer open, so an after-commit callback cannot be registered.',
            );
        }

        $this->afterCommit[] = $callback;
    }

    /**
     * @internal OrmFactory::transaction() takes the list once the session
     *           ended, to run it only when that session committed.
     *
     * @return list<callable(): void>
     */
    public function takeAfterCommit(): array
    {
        $callbacks = $this->afterCommit;
        $this->afterCommit = [];

        return $callbacks;
    }

    /** @throws TransactionException when the session's transaction reports no identity */
    #[\Override]
    public function databaseIdentity(): string
    {
        if ($this->transaction instanceof ReportsDatabaseIdentity) {
            return $this->transaction->databaseIdentity();
        }

        throw new TransactionException(
            'This session\'s transaction (' . $this->transaction::class . ') does not implement '
            . ReportsDatabaseIdentity::class . ', so the database it writes to is unknown.',
        );
    }

    /** @throws InvalidEntityStateException */
    #[\Override]
    public function commit(): never
    {
        throw InvalidEntityStateException::sessionOwnsTransaction('commit');
    }

    /** @throws InvalidEntityStateException */
    #[\Override]
    public function rollback(): never
    {
        throw InvalidEntityStateException::sessionOwnsTransaction('rollback');
    }

    /** @throws InvalidEntityStateException */
    #[\Override]
    public function close(): never
    {
        throw InvalidEntityStateException::sessionOwnsTransaction('close');
    }

    /** @throws InvalidEntityStateException */
    #[\Override]
    public function beginTransaction(): never
    {
        throw InvalidEntityStateException::sessionOwnsTransaction('beginTransaction');
    }
}
