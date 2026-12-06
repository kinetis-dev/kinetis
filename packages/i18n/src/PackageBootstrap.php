<?php

declare(strict_types=1);

namespace Kinetis\I18n;

use Kinetis\Config\Config;
use Kinetis\Container\AppScope;
use Kinetis\Container\PackageBootstrapInterface;
use Kinetis\Container\RequestScope;
use Kinetis\Runtime\AppEnvironment;
use Psr\Log\LoggerInterface;

/**
 * Declared via extra.kinetis and run ahead of the application's own
 * bootstrap.php.
 *
 * Reads APP_LOCALE and APP_LOCALES once and binds the
 * {@see LocaleNegotiator} and a lazy {@see Translator} on the application
 * scope; the Translator warns about missing keys only in development.
 * Every request scope gets a lazy {@see CurrentLocale} on APP_LOCALE,
 * which {@see Middleware\LocaleMiddleware} replaces. {@see MessageCatalogues}
 * is bound by the framework from this package's discovery section.
 */
final class PackageBootstrap implements PackageBootstrapInterface
{
    #[\Override]
    public function register(AppScope $app, Config $config): void
    {
        $negotiator = LocaleNegotiator::fromConfig($config);
        $app->instance(LocaleNegotiator::class, $negotiator);

        $app->bind(Translator::class, static fn (AppScope $app): Translator => new Translator(
            $app->get(MessageCatalogues::class),
            $negotiator->default,
            $app->get(LoggerInterface::class),
            $app->get(AppEnvironment::class) === AppEnvironment::Development,
        ));

        $app->onRequestScopeCreated(static function (RequestScope $scope) use ($negotiator): void {
            $scope->bind(
                CurrentLocale::class,
                static fn (RequestScope $scope): CurrentLocale => new CurrentLocale(
                    $negotiator->default,
                    $scope->get(Translator::class),
                ),
            );
        });
    }
}
