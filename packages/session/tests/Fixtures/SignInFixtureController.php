<?php

declare(strict_types=1);

namespace Kinetis\Session\Tests\Fixtures;

use Kinetis\Http\Attributes\Get;
use Kinetis\Http\Attributes\Middleware;
use Kinetis\Session\Middleware\SessionMiddleware;
use Kinetis\Session\Session;

#[Middleware(SessionMiddleware::class)]
final readonly class SignInFixtureController
{
    public function __construct(private Session $session) {}

    #[Get('/sign-in/{id}')]
    public function signIn(int $id): array
    {
        $this->session->signIn($id);

        return ['signedIn' => $id];
    }

    #[Get('/whoami-raw')]
    public function raw(): array
    {
        return ['userId' => $this->session->userId(), 'at' => $this->session->authenticatedAt()];
    }
}
