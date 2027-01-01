<?php

declare(strict_types=1);

namespace Kinetis\QueryBuilder\Tests\Fixtures;

use Kinetis\Persistence\Contract\MysqlLink;
use Kinetis\Persistence\Contract\SqlResult;
use Kinetis\Persistence\Contract\SqlTransaction;
use LogicException;
use Throwable;

/**
 * A MySQL link whose every statement throws $failure, counting the
 * attempts.
 */
final class FailingMysqlLink implements MysqlLink
{
    public int $attempts = 0;

    public function __construct(
        private readonly Throwable $failure,
    ) {}

    #[\Override]
    public function query(string $sql): SqlResult
    {
        $this->attempts++;

        throw $this->failure;
    }

    /**
     * @param list<mixed> $params
     */
    #[\Override]
    public function execute(string $sql, array $params = []): SqlResult
    {
        $this->attempts++;

        throw $this->failure;
    }

    #[\Override]
    public function beginTransaction(): SqlTransaction
    {
        throw new LogicException(self::class . ' does not support transactions.');
    }

    #[\Override]
    public function close(): void
    {
    }

    #[\Override]
    public function isClosed(): bool
    {
        return false;
    }
}
