<?php

declare(strict_types=1);

namespace Kinetis\Passkeys\Tests\Fixtures;

use Kinetis\Http\Attributes\Get;
use Kinetis\Http\Attributes\Middleware;
use Kinetis\Http\Attributes\Post;
use Kinetis\Http\Responses\JsonResponse;
use Kinetis\Passkeys\PasskeyCeremonies;
use Kinetis\Session\Middleware\SessionMiddleware;
use Kinetis\Session\Session;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

#[Middleware(SessionMiddleware::class)]
final readonly class PasskeyLoginFixtureController
{
    public function __construct(
        private PasskeyCeremonies $passkeys,
        private Session $session,
    ) {}

    #[Get('/passkeys/login/options')]
    public function options(): array
    {
        return $this->passkeys->loginOptions($this->session);
    }

    #[Post('/passkeys/login')]
    public function login(ServerRequestInterface $request): ResponseInterface
    {
        $userId = $this->passkeys->login($this->session, (string) $request->getBody());

        return $userId === null
            ? JsonResponse::create(['error' => 'Passkey not accepted.'], 401)
            : JsonResponse::create(['userId' => $userId]);
    }
}
