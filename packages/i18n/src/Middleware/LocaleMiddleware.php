<?php

declare(strict_types=1);

namespace Kinetis\I18n\Middleware;

use Kinetis\Container\RequestScope;
use Kinetis\I18n\CurrentLocale;
use Kinetis\I18n\Locale;
use Kinetis\I18n\LocaleNegotiator;
use Kinetis\I18n\LocaleResolverInterface;
use Kinetis\I18n\Translator;
use Kinetis\Validation\Exception\ValidationException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Chooses the request's locale and translates the validation failures
 * raised beneath it.
 *
 * Route middleware, attached with #[Middleware] or a group after the
 * authentication and session middleware, so an application resolver can
 * read the user or the session. The locale is the bound
 * {@see LocaleResolverInterface}'s answer when it gives one, then the
 * Accept-Language choice among APP_LOCALES, then APP_LOCALE; it replaces
 * this request's {@see CurrentLocale}.
 *
 * A {@see ValidationException} on the way out is rethrown with each
 * violation passed through {@see Translator::translateViolation()}. It
 * cannot be global middleware: the exception handler runs outside every
 * registrable middleware and renders after this request's scope is gone.
 */
final readonly class LocaleMiddleware implements MiddlewareInterface
{
    public function __construct(
        private RequestScope $scope,
        private LocaleNegotiator $negotiator,
        private Translator $translator,
    ) {}

    #[\Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $locale = $this->resolverLocale($request) ?? $this->negotiator->negotiate($request->getHeaderLine('Accept-Language'));
        $this->scope->instance(CurrentLocale::class, new CurrentLocale($locale, $this->translator));

        try {
            return $handler->handle($request);
        } catch (ValidationException $e) {
            $violations = [];

            foreach ($e->violations as $violation) {
                $violations[] = $this->translator->translateViolation($violation, $locale);
            }

            throw ValidationException::fromViolations($violations);
        }
    }

    private function resolverLocale(ServerRequestInterface $request): ?Locale
    {
        if (!$this->scope->isRegistered(LocaleResolverInterface::class)) {
            return null;
        }

        /** @var LocaleResolverInterface $resolver */
        $resolver = $this->scope->get(LocaleResolverInterface::class);

        return $resolver->resolve($request);
    }
}
