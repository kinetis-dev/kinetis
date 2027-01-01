<?php

declare(strict_types=1);

use Kinetis\Persistence\Contract\SqlLink;
use Kinetis\QueryBuilder\Query;

function plantedQueryGroupByRaw(SqlLink $link): void
{
    new Query($link)->table('users')->groupByRaw((string) $_GET['fragment'])->get();
}
