<?php

declare(strict_types=1);

namespace Kinetis\DatabaseBridge\Tests\Fixtures;

use Kinetis\Persistence\Contract\MysqlLink;
use Kinetis\Persistence\Contract\MysqlTransaction;
use Kinetis\Persistence\Contract\ReportsDatabaseIdentity;
use Kinetis\Persistence\Contract\ReportsJsonDepth;
use Kinetis\Persistence\Contract\SqlResult;
use Kinetis\Persistence\Driver\BufferedSqlResult;
use Throwable;

/**
 * A MySQL client standing in for one server: every statement is
 * recorded and answered with a row naming $server, or throws $failure
 * while one is set.
 */
final class ServerMysqlLink implements MysqlLink, ReportsDatabaseIdentity, ReportsJsonDepth
{
    /** @var list<string> */
    public array $statements = [];

    public int $begins = 0;

    public int $closeCalls = 0;

    public ?Throwable $failure = null;

    public function __construct(public readonly string $server) {}

    #[\Override]
    public function query(string $sql): SqlResult
    {
        $this->statements[] = $sql;

        if ($this->failure !== null) {
            throw $this->failure;
        }

        return new BufferedSqlResult([['server' => $this->server]], 1, null);
    }

    #[\Override]
    public function execute(string $sql, array $params = []): SqlResult
    {
        return $this->query($sql);
    }

    #[\Override]
    public function beginTransaction(): MysqlTransaction
    {
        $this->begins++;

        return new ServerMysqlTransaction($this);
    }

    #[\Override]
    public function close(): void
    {
        $this->closeCalls++;
    }

    #[\Override]
    public function isClosed(): bool
    {
        return $this->closeCalls > 0;
    }

    #[\Override]
    public function databaseIdentity(): string
    {
        return "mysql://{$this->server}:3306/app";
    }

    #[\Override]
    public function jsonDepth(): int
    {
        return 100;
    }
}
