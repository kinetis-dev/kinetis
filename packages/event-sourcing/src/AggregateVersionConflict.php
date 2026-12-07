<?php

declare(strict_types=1);

namespace Kinetis\EventSourcing;

use EventSauce\EventSourcing\EventSauceException;
use Kinetis\Persistence\Exception\QueryException;
use RuntimeException;

/**
 * An append lost the race for a stream version: another writer committed
 * or holds that version of the same aggregate. The database's unique key
 * decided it; the previous exception is the refused INSERT.
 *
 * Let it propagate out of the transaction callback. Catching it there and
 * returning leaves the transaction to commit: PostgreSQL then refuses the
 * COMMIT, while MySQL and MariaDB commit everything else the transaction
 * wrote.
 */
final class AggregateVersionConflict extends RuntimeException implements EventSauceException
{
    public static function appending(string $aggregateRootType, QueryException $previous): self
    {
        return new self(
            "Another writer appended to this {$aggregateRootType} stream first. Retrieve the aggregate again and "
            . 'decide on its current state.',
            0,
            $previous,
        );
    }
}
