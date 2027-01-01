<?php

declare(strict_types=1);

use Kinetis\Persistence\Contract\SqlLink;

function plantedSqlLinkQuery(SqlLink $link): void
{
    $link->query("SELECT * FROM users WHERE name = '" . (string) $_GET['name'] . "'");
}
