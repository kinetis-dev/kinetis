<?php

declare(strict_types=1);

namespace Kinetis\Persistence\Contract;

/**
 * A link that runs several statements at once on several pooled
 * connections, all from the calling Fiber: MysqliAsyncClient and
 * PgsqlAsyncClient. Reach it through {@see \Kinetis\Persistence\executeAll()},
 * which runs the statements one after another on any other link.
 */
interface ExecutesBatches
{
    /**
     * Runs every statement as {@see SqlLink::execute()} would, each on its
     * own pooled connection while the pool has one to lend, and waits for
     * all of them.
     *
     * Every statement is pre-flighted first: one refusal refuses the whole
     * batch, and nothing is sent. After that every statement runs, whatever
     * happens to the others, and once all of them have finished the
     * lowest-index failure is rethrown.
     *
     * @param list<array{string, list<mixed>}> $statements [sql, params] pairs
     * @return list<SqlResult> in statement order
     */
    public function executeAll(array $statements): array;
}
