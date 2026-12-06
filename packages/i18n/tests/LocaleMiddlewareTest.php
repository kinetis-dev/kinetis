<?php

declare(strict_types=1);

namespace Kinetis\I18n\Tests;

use Closure;
use Kinetis\Config\Config;
use Kinetis\Container\AppScope;
use Kinetis\Container\RequestScope;
use Kinetis\I18n\CurrentLocale;
use Kinetis\I18n\Locale;
use Kinetis\I18n\LocaleResolverInterface;
use Kinetis\I18n\MessageCatalogues;
use Kinetis\I18n\Middleware\LocaleMiddleware;
use Kinetis\I18n\PackageBootstrap;
use Kinetis\I18n\Tests\Fixtures\Catalogues;
use Kinetis\Validation\Constraints\MinLength;
use Kinetis\Validation\Exception\ValidationException;
use Kinetis\Validation\Hydrator;
use Kinetis\Validation\Violation;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class LocaleMiddlewareTest extends TestCase
{
    private static function scope(?LocaleResolverInterface $resolver = null): RequestScope
    {
        $app = new AppScope();
        $app->instance(MessageCatalogues::class, Catalogues::live());
        new PackageBootstrap()->register($app, new Config(['APP_LOCALE' => 'en', 'APP_LOCALES' => 'en,de,fr,pt-BR']));

        if ($resolver !== null) {
            $app->instance(LocaleResolverInterface::class, $resolver);
        }

        $app->boot();

        return $app->createRequestScope();
    }

    /**
     * @param Closure(ServerRequestInterface): ResponseInterface $handle
     */
    private static function handler(Closure $handle): RequestHandlerInterface
    {
        return new readonly class ($handle) implements RequestHandlerInterface {
            /** @param Closure(ServerRequestInterface): ResponseInterface $handle */
            public function __construct(private Closure $handle) {}

            #[\Override]
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return ($this->handle)($request);
            }
        };
    }

    private static function localeSeenBy(RequestScope $scope, string $acceptLanguage): string
    {
        $seen = null;
        $scope->get(LocaleMiddleware::class)->process(
            new ServerRequest('GET', '/', ['Accept-Language' => $acceptLanguage]),
            self::handler(static function () use ($scope, &$seen): ResponseInterface {
                $seen = $scope->get(CurrentLocale::class)->locale->tag;

                return new Response();
            }),
        );

        self::assertIsString($seen);

        return $seen;
    }

    /**
     * @param list<Violation> $violations
     * @return list<Violation>
     */
    private static function translated(string $acceptLanguage, array $violations): array
    {
        $scope = self::scope();

        try {
            $scope->get(LocaleMiddleware::class)->process(
                new ServerRequest('POST', '/', ['Accept-Language' => $acceptLanguage]),
                self::handler(static fn (): never => throw ValidationException::fromViolations($violations)),
            );
        } catch (ValidationException $e) {
            return $e->violations;
        }

        self::fail('The validation failure did not leave the middleware.');
    }

    public function test_a_request_scope_starts_on_app_locale(): void
    {
        self::assertSame('en', self::scope()->get(CurrentLocale::class)->locale->tag);
    }

    public function test_accept_language_replaces_this_requests_current_locale(): void
    {
        self::assertSame('de', self::localeSeenBy(self::scope(), 'fr;q=0.4, de'));
    }

    public function test_the_application_resolver_wins_over_accept_language(): void
    {
        $resolver = new class implements LocaleResolverInterface {
            #[\Override]
            public function resolve(ServerRequestInterface $request): ?Locale
            {
                return new Locale('ja');
            }
        };

        self::assertSame('ja', self::localeSeenBy(self::scope($resolver), 'de'));
    }

    public function test_a_resolver_returning_null_leaves_the_choice_to_negotiation(): void
    {
        $resolver = new class implements LocaleResolverInterface {
            #[\Override]
            public function resolve(ServerRequestInterface $request): ?Locale
            {
                return null;
            }
        };

        self::assertSame('fr', self::localeSeenBy(self::scope($resolver), 'fr'));
    }

    public function test_built_in_messages_are_translated_and_code_path_and_parameters_kept(): void
    {
        $original = [
            Hydrator::requiredViolation(['name']),
            new MinLength(3)->validate('ab')?->under('items', 2, 'title') ?? self::fail('MinLength accepted "ab".'),
        ];

        $violations = self::translated('fr', $original);

        self::assertCount(2, $violations);
        self::assertSame('est obligatoire.', $violations[0]->message);
        self::assertSame('doit contenir au moins 3 caractères.', $violations[1]->message);

        foreach ($original as $i => $violation) {
            self::assertSame($violation->code, $violations[$i]->code);
            self::assertSame($violation->path, $violations[$i]->path);
            self::assertSame($violation->parameters, $violations[$i]->parameters);
        }
    }

    public function test_an_application_message_under_a_built_in_code_is_kept(): void
    {
        $violations = self::translated('fr', [new Violation(['terms'], 'required', 'You must accept the terms.')]);

        self::assertSame('You must accept the terms.', $violations[0]->message);
    }

    public function test_the_application_catalogue_overrides_the_package_key_by_key(): void
    {
        $violations = self::translated('de', [
            Hydrator::requiredViolation(['name']),
            new Violation(['terms'], 'required', 'You must accept the terms.'),
            new Violation(['email'], 'email', 'must be a valid email address.'),
        ]);

        self::assertSame('Bitte ausfüllen.', $violations[0]->message);
        self::assertSame('Bitte ausfüllen.', $violations[1]->message);
        self::assertSame('muss eine gültige E-Mail-Adresse sein.', $violations[2]->message);
        self::assertSame('Please write something.', self::translated('en', [new Violation([], 'not_blank', 'must not be blank.')])[0]->message);
    }

    public function test_a_code_without_a_catalogue_key_is_kept(): void
    {
        $violations = self::translated('de', [new Violation(['sku'], 'sku_taken', 'is already taken.')]);

        self::assertSame('is already taken.', $violations[0]->message);
    }

    /** A 422 stays a 422: a pattern its parameters cannot fill leaves the violation as raised. */
    public function test_a_violation_its_pattern_cannot_format_is_kept(): void
    {
        $violation = new Violation(['until'], 'before', 'must be before tomorrow.', ['limit' => 'tomorrow']);

        self::assertSame([$violation], self::translated('en', [$violation]));
    }
}
