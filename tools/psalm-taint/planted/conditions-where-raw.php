<?php

declare(strict_types=1);

use Kinetis\Persistence\Contract\SqlLink;
use Kinetis\QueryBuilder\Conditions;
use Kinetis\QueryBuilder\Query;

function plantedConditionsWhereRaw(SqlLink $link): void
{
    new Query($link)
        ->table('users')
        ->whereGroup(static fn (Conditions $group): Conditions => $group->whereRaw((string) $_GET['fragment']))
        ->get();
}
