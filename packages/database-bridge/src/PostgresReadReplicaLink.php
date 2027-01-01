<?php

declare(strict_types=1);

namespace Kinetis\DatabaseBridge;

use Kinetis\Persistence\Contract\ExecutesBatches;
use Kinetis\Persistence\Contract\PostgresLink;
use Kinetis\Persistence\Contract\PostgresTransaction;
use Kinetis\Persistence\Contract\ReportsDatabaseIdentity;
use Kinetis\Persistence\Contract\ReportsJsonDepth;
use Kinetis\Persistence\Contract\RoutesReads;

/**
 * A safe HTTP request's link to a PostgreSQL connection with read replicas;
 * see {@see RoutesToReadReplicas}. Its identity and JSON depth are the
 * primary's.
 */
final class PostgresReadReplicaLink implements PostgresLink, RoutesReads, ExecutesBatches, ReportsDatabaseIdentity, ReportsJsonDepth
{
    use RoutesToReadReplicas;

    public function __construct(
        private readonly PostgresLink&ReportsDatabaseIdentity&ReportsJsonDepth $primary,
        private readonly ReadReplicas $replicas,
    ) {}

    #[\Override]
    public function beginTransaction(): PostgresTransaction
    {
        $this->pinned = true;

        return $this->primary->beginTransaction();
    }
}
