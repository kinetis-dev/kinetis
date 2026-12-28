<?php

declare(strict_types=1);

namespace Kinetis\Tests\Http\Fixtures;

use Kinetis\Http\Attributes\Middleware;
use Kinetis\Http\Attributes\Post;
use Kinetis\Tests\Fixtures\FixtureHttpStatusException;

#[Middleware(CurrentUserMiddleware::class)]
#[Middleware(RequiredIdempotencyMiddleware::class)]
final readonly class IdempotentFixtureController
{
    /**
     * A fresh identifier per run, so a replay is told apart from a second
     * run by its body alone.
     */
    #[Post('/idempotent/orders')]
    public function create(): array
    {
        return ['order' => bin2hex(random_bytes(8))];
    }

    /** Thrown here, rendered as a 400 by ExceptionHandlerMiddleware later. */
    #[Post('/idempotent/rejected')]
    public function reject(): never
    {
        throw new FixtureHttpStatusException('rejected ' . bin2hex(random_bytes(8)));
    }
}
