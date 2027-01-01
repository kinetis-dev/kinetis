<?php

declare(strict_types=1);

use Kinetis\Http\Responses\HtmlResponse;
use Kinetis\Persistence\Contract\SqlLink;
use Kinetis\QueryBuilder\Query;

// Request values that reach the database as bound parameters, as a
// structured where() value, or cast to an integer, and one escaped into
// HTML: none is a finding.
function safeRequestValues(SqlLink $link): void
{
    $name = (string) $_GET['name'];

    $link->execute('SELECT * FROM users WHERE name = ?', [$name]);
    $link->query('SELECT * FROM users WHERE id = ' . (int) $_GET['id']);

    new Query($link)
        ->table('users')
        ->where('name', '=', $name)
        ->whereRaw('lower(email) = ?', [$name])
        ->orderByRaw('created_at DESC')
        ->get();

    HtmlResponse::create('<p>Hello ' . htmlspecialchars($name) . '</p>');
}
