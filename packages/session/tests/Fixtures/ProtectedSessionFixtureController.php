<?php

declare(strict_types=1);

namespace Kinetis\Session\Tests\Fixtures;

use Kinetis\Http\Attributes\Get;
use Kinetis\Http\Attributes\Middleware;
use Kinetis\Http\CurrentUserInterface;
use Kinetis\Session\Middleware\SessionAuthMiddleware;
use Kinetis\Session\Middleware\SessionMiddleware;

#[Middleware(SessionMiddleware::class)]
#[Middleware(SessionAuthMiddleware::class)]
final readonly class ProtectedSessionFixtureController
{
    public function __construct(private CurrentUserInterface $user) {}

    #[Get('/me')]
    public function me(): array
    {
        return ['id' => $this->user->id()];
    }
}
