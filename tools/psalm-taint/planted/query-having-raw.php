<?php

declare(strict_types=1);

use Kinetis\Persistence\Contract\SqlLink;
use Kinetis\QueryBuilder\Query;

function plantedQueryHavingRaw(SqlLink $link): void
{
    new Query($link)->table('users')->groupBy('team')->havingRaw((string) $_GET['fragment'])->get();
}
