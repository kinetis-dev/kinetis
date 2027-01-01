<?php

declare(strict_types=1);

use Kinetis\Persistence\Contract\SqlLink;
use Kinetis\QueryBuilder\Query;

function plantedQueryOrderByRaw(SqlLink $link): void
{
    new Query($link)->table('users')->orderByRaw((string) $_GET['fragment'])->get();
}
