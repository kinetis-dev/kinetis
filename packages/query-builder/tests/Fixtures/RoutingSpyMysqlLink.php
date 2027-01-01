<?php

declare(strict_types=1);

namespace Kinetis\QueryBuilder\Tests\Fixtures;

use Kinetis\Persistence\Contract\MysqlLink;
use Kinetis\Persistence\Contract\PostgresLink;
use Kinetis\Persistence\Contract\RoutesReads;
use Kinetis\Persistence\Exception\ConnectionException;

/**
 * A MySQL link that routes reads to $readers, one per reader() call until
 * the last, which it keeps answering. readerFailed() records the failure
 * and rethrows it unless $moves is set, in which case reader() answers
 * the next entry from then on. Its own query()/execute() calls are
 * recorded like any spy's.
 */
final class RoutingSpyMysqlLink implements MysqlLink, RoutesReads
{
    use RecordsCalls;

    /** @var list<array{MysqlLink|PostgresLink, ConnectionException}> */
    public array $failures = [];

    private int $current = 0;

    /**
     * @param non-empty-list<MysqlLink> $readers
     */
    public function __construct(
        private readonly array $readers,
        private readonly bool $moves = false,
    ) {}

    #[\Override]
    public function reader(): MysqlLink
    {
        return $this->readers[$this->current];
    }

    #[\Override]
    public function readerFailed(MysqlLink|PostgresLink $reader, ConnectionException $failure): void
    {
        $this->failures[] = [$reader, $failure];

        if (!$this->moves || !isset($this->readers[$this->current + 1])) {
            throw $failure;
        }

        $this->current++;
    }
}
