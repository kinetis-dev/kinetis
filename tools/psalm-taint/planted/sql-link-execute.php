<?php

declare(strict_types=1);

use Kinetis\Persistence\Contract\MysqlLink;

// Through a sub-interface: the sink SqlLink declares reaches every link.
function plantedSqlLinkExecute(MysqlLink $link): void
{
    $link->execute('SELECT * FROM users ORDER BY ' . (string) $_GET['sort']);
}
