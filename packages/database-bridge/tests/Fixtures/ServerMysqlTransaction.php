<?php

declare(strict_types=1);

namespace Kinetis\DatabaseBridge\Tests\Fixtures;

use Kinetis\Persistence\Contract\MysqlTransaction;
use Kinetis\Persistence\Contract\SqlResult;
use LogicException;

/** A transaction on a ServerMysqlLink, running its statements there. */
final class ServerMysqlTransaction implements MysqlTransaction
{
    private bool $active = true;

    public function __construct(private readonly ServerMysqlLink $link) {}

    #[\Override]
    public function query(string $sql): SqlResult
    {
        return $this->link->query($sql);
    }

    #[\Override]
    public function execute(string $sql, array $params = []): SqlResult
    {
        return $this->link->query($sql);
    }

    #[\Override]
    public function beginTransaction(): MysqlTransaction
    {
        throw new LogicException('No nested transactions.');
    }

    #[\Override]
    public function commit(): void
    {
        $this->active = false;
    }

    #[\Override]
    public function rollback(): void
    {
        $this->active = false;
    }

    #[\Override]
    public function afterCommit(callable $callback): void
    {
    }

    #[\Override]
    public function isActive(): bool
    {
        return $this->active;
    }

    #[\Override]
    public function close(): void
    {
        $this->active = false;
    }

    #[\Override]
    public function isClosed(): bool
    {
        return !$this->active;
    }
}
