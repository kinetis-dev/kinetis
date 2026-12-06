<?php

declare(strict_types=1);

namespace Kinetis\I18n;

use Psr\Http\Message\ServerRequestInterface;

/**
 * The application's own choice of locale for a request: a stored user
 * preference, a route parameter, a session value.
 *
 * Optional. Bind one in bootstrap.php, on the application scope or on
 * every request scope; {@see Middleware\LocaleMiddleware} resolves it
 * from the request scope, so it can inject the current user or session.
 * Its answer wins over Accept-Language and is not limited to
 * APP_LOCALES. Returning null leaves the choice to negotiation.
 */
interface LocaleResolverInterface
{
    public function resolve(ServerRequestInterface $request): ?Locale;
}
