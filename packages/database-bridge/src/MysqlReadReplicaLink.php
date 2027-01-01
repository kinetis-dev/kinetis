<?php

declare(strict_types=1);

namespace Kinetis\DatabaseBridge;

use Kinetis\Persistence\Contract\ExecutesBatches;
use Kinetis\Persistence\Contract\MysqlLink;
use Kinetis\Persistence\Contract\MysqlTransaction;
use Kinetis\Persistence\Contract\ReportsDatabaseIdentity;
use Kinetis\Persistence\Contract\ReportsJsonDepth;
use Kinetis\Persistence\Contract\RoutesReads;

/**
 * A safe HTTP request's link to a MySQL connection with read replicas;
 * see {@see RoutesToReadReplicas}. Its identity and JSON depth are the
 * primary's.
 */
final class MysqlReadReplicaLink implements MysqlLink, RoutesReads, ExecutesBatches, ReportsDatabaseIdentity, ReportsJsonDepth
{
    use RoutesToReadReplicas;

    public function __construct(
        private readonly MysqlLink&ReportsDatabaseIdentity&ReportsJsonDepth $primary,
        private readonly ReadReplicas $replicas,
    ) {}

    #[\Override]
    public function beginTransaction(): MysqlTransaction
    {
        $this->pinned = true;

        return $this->primary->beginTransaction();
    }
}
