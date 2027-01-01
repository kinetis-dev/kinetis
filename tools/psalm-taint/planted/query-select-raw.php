<?php

declare(strict_types=1);

use Kinetis\Persistence\Contract\SqlLink;
use Kinetis\QueryBuilder\Query;

function plantedQuerySelectRaw(SqlLink $link): void
{
    new Query($link)->table('users')->selectRaw((string) $_GET['fragment'])->get();
}
