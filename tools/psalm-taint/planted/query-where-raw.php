<?php

declare(strict_types=1);

use Kinetis\Persistence\Contract\SqlLink;
use Kinetis\QueryBuilder\Query;

function plantedQueryWhereRaw(SqlLink $link): void
{
    new Query($link)->table('users')->whereRaw((string) $_GET['fragment'])->get();
}
