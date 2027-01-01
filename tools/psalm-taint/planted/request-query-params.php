<?php

declare(strict_types=1);

use Kinetis\Persistence\Contract\SqlLink;
use Psr\Http\Message\ServerRequestInterface;

// A controller's request value: Psalm's PSR-7 stub marks it as input.
function plantedRequestQueryParams(SqlLink $link, ServerRequestInterface $request): void
{
    $sort = $request->getQueryParams()['sort'] ?? 'id';
    $link->query('SELECT * FROM users ORDER BY ' . (is_string($sort) ? $sort : 'id'));
}
