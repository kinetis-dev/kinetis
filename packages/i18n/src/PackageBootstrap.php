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
 * Every request scope resolves a lazy {@see CurrentLocale} on APP_LOCALE,
 * declared once through AppScope::bindRequestScoped(), which
 * {@see Middleware\LocaleMiddleware} replaces on its scope. {@see MessageCatalogues}
 * is bound by the framework from this package's discovery section.
 */
final class PackageBootstrap implements PackageBootstrapInterface
{
    #[\Override]
    public function register(AppScope $app, Config $config): void
    {
        $negotiator = LocaleNegotiator::fromConfig($config);
        $app->instance(LocaleNegotiator::class, $negotiator);

        $app->bind(Translator::class, static function (AppScope $app) use ($negotiator): Translator {
            /** @var MessageCatalogues $catalogues */
            $catalogues = $app->get(MessageCatalogues::class);
            /** @var LoggerInterface $logger */
            $logger = $app->get(LoggerInterface::class);

            return new Translator(
                $catalogues,
                $negotiator->default,
                $logger,
                $app->get(AppEnvironment::class) === AppEnvironment::Development,
            );
        });

        $app->bindRequestScoped(
            CurrentLocale::class,
            static function (RequestScope $scope) use ($negotiator): CurrentLocale {
                /** @var Translator $translator */
                $translator = $scope->get(Translator::class);

                return new CurrentLocale($negotiator->default, $translator);
            },
        );
    }
}
