<?php

declare(strict_types=1);

namespace Kinetis\Session\Tests\Fixtures;

use Kinetis\Http\Attributes\Get;
use Kinetis\Http\Attributes\Middleware;
use Kinetis\Session\Middleware\SessionAuthMiddleware;

/** SessionAuthMiddleware with no SessionMiddleware ahead of it. */
final readonly class SessionAuthWithoutSessionFixtureController
{
    #[Get('/me-without-session')]
    #[Middleware(SessionAuthMiddleware::class)]
    public function me(): array
    {
        return ['reached' => true];
    }
}
