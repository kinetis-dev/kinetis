<?php

declare(strict_types=1);

namespace Kinetis\AmphpAdapter\Tests\Integration\App\Http;

use Fiber;
use Kinetis\Async\Timer;
use Kinetis\Auth\BearerAuthMiddleware;
use Kinetis\Container\RequestScope;
use Kinetis\Http\Attributes\Get;
use Kinetis\Http\Attributes\Middleware;
use Kinetis\Http\CurrentUserInterface;
use Kinetis\I18n\CurrentLocale;
use Kinetis\I18n\Middleware\LocaleMiddleware;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Reads the request's identity and locale, suspends for `?wait=` seconds
 * while other requests run, and reads them again.
 */
final readonly class IsolationController
{
    public function __construct(
        private RequestScope $scope,
    ) {}

    /**
     * @return array<string, mixed>
     */
    #[Get('/whoami')]
    #[Middleware(BearerAuthMiddleware::class)]
    #[Middleware(LocaleMiddleware::class)]
    public function whoami(ServerRequestInterface $request): array
    {
        $before = $this->observe();
        Timer::delay((float) ($request->getQueryParams()['wait'] ?? 0));
        $after = $this->observe();

        return ['before' => $before, 'after' => $after, 'pid' => getmypid()];
    }

    /**
     * @return array{user: string|int, locale: string, scope: int}
     */
    private function observe(): array
    {
        /** @var CurrentUserInterface $user */
        $user = $this->scope->get(CurrentUserInterface::class);
        /** @var CurrentLocale $locale */
        $locale = $this->scope->get(CurrentLocale::class);

        return ['user' => $user->id(), 'locale' => $locale->locale->tag, 'scope' => spl_object_id($this->scope)];
    }
}
