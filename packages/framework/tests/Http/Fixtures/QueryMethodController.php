<?php

declare(strict_types=1);

namespace Kinetis\Tests\Http\Fixtures;

use Kinetis\Http\Attributes\Body;
use Kinetis\Http\Attributes\Get;
use Kinetis\Http\Attributes\Head;
use Kinetis\Http\Attributes\QueryMethod;

/** A QUERY route binding its body, and a GET route with an explicit HEAD route beside one without. */
final readonly class QueryMethodController
{
    #[QueryMethod('/users/search')]
    public function search(#[Body] CreateUserRequest $criteria): array
    {
        return ['name' => $criteria->name];
    }

    #[Get('/reports')]
    public function reports(): array
    {
        return [];
    }

    #[Head('/reports')]
    public function reportsHead(): array
    {
        return [];
    }

    #[Get('/archive')]
    public function archive(): array
    {
        return [];
    }
}
