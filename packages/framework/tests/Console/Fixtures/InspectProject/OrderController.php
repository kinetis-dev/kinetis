<?php

declare(strict_types=1);

namespace Kinetis\Tests\Console\Fixtures\InspectProject;

use Kinetis\Http\Attributes\Get;
use Kinetis\Http\Attributes\Middleware;

#[Middleware('@audited')]
final class OrderController
{
    #[Get('/orders/{id}', where: ['id' => '\d+'])]
    #[Middleware(OrderRouteMiddleware::class)]
    public function show(string $id): string
    {
        return $id;
    }
}
