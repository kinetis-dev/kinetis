<?php

declare(strict_types=1);

namespace Kinetis\Tests\Http\Fixtures;

use Kinetis\Http\Attributes\Middleware;
use Kinetis\Http\Attributes\Post;
use Kinetis\Http\Middleware\CrossOriginProtectionMiddleware;
use Kinetis\Http\Responses\JsonResponse;
use Psr\Http\Message\ResponseInterface;

final readonly class CrossOriginProtectedController
{
    #[Post('/cross-origin/open')]
    public function open(): ResponseInterface
    {
        return JsonResponse::create(['handled' => 'open']);
    }

    #[Post('/cross-origin/guarded')]
    #[Middleware(CrossOriginProtectionMiddleware::class)]
    public function guarded(): ResponseInterface
    {
        return JsonResponse::create(['handled' => 'guarded']);
    }
}
