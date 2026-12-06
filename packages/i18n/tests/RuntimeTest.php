<?php

declare(strict_types=1);

namespace Kinetis\I18n\Tests;

use Fiber;
use Kinetis\Cache\CacheStore;
use Kinetis\Cache\CommandCache;
use Kinetis\Cache\CompiledCache;
use Kinetis\Cache\DiscoveryContext;
use Kinetis\Cache\EventCache;
use Kinetis\Cache\HttpCache;
use Kinetis\Cache\PluginCache;
use Kinetis\Config\Config;
use Kinetis\Container\AppScope;
use Kinetis\I18n\CurrentLocale;
use Kinetis\I18n\Locale;
use Kinetis\I18n\MessageCatalogues;
use Kinetis\I18n\PackageBootstrap;
use Kinetis\I18n\Tests\Fixtures\Catalogues;
use Kinetis\I18n\Translator;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** The package as the persistent runtime holds it: bootstrapped, scoped and compiled. */
final class RuntimeTest extends TestCase
{
    /**
     * Each request scope starts on APP_LOCALE and keeps the locale it
     * was given while another request, interleaved on the same worker,
     * holds a different one.
     */
    public function test_two_concurrent_request_fibers_keep_their_own_locale(): void
    {
        $app = new AppScope();
        $app->instance(MessageCatalogues::class, Catalogues::live());
        new PackageBootstrap()->register($app, new Config(['APP_LOCALE' => 'en', 'APP_LOCALES' => 'en,de,pt-BR']));
        $app->boot();

        $output = [];
        $request = static function (string $tag) use ($app, &$output): void {
            $scope = $app->createRequestScope();
            $output[$tag][] = $scope->get(CurrentLocale::class)->locale->tag;
            $scope->instance(CurrentLocale::class, new CurrentLocale(new Locale($tag), $scope->get(Translator::class)));
            Fiber::suspend();
            $output[$tag][] = $scope->get(CurrentLocale::class)->t('greeting', ['name' => 'Ada']);
            Fiber::suspend();
            $output[$tag][] = $scope->get(CurrentLocale::class)->t('inbox', ['count' => 2]);
            $scope->dispose();
        };

        $german = new Fiber($request);
        $brazilian = new Fiber($request);
        $german->start('de');
        $brazilian->start('pt-BR');
        $german->resume();
        $brazilian->resume();
        $brazilian->resume();
        $german->resume();

        self::assertTrue($german->isTerminated() && $brazilian->isTerminated());
        self::assertSame(['en', 'Hallo, Ada.', '2 Nachrichten'], $output['de']);
        self::assertSame(['en', 'Olá, Ada.', '2 messages'], $output['pt-BR']);
    }

    /**
     * The catalogues as a production boot loads them, written to
     * `.kinetis-cache` through the framework's cache store and required
     * back, translate every key of every locale exactly as a live read.
     */
    public function test_compiled_catalogues_translate_exactly_like_live_ones(): void
    {
        $data = MessageCatalogues::compile(new DiscoveryContext(Catalogues::PROJECT));
        $directory = sys_get_temp_dir() . '/kinetis_i18n_cache_' . bin2hex(random_bytes(8));
        $store = new CacheStore($directory);

        try {
            $store->write(new CompiledCache(
                http: new HttpCache(routes: [], httpBindingPlans: [], hydrationPlans: [], globalMiddleware: [], openApiMiddleware: []),
                commands: new CommandCache([]),
                events: new EventCache([]),
                plugins: new PluginCache([MessageCatalogues::class => $data]),
            ));
            $reloaded = $store->load();
        } finally {
            foreach (glob($directory . '/*') ?: [] as $entry) {
                is_dir($entry) ? @rmdir($entry) : @unlink($entry);
            }

            @rmdir($directory);
        }

        self::assertNotNull($reloaded);
        /** @var array<string, mixed> $artifact */
        $artifact = $reloaded->plugins->data[MessageCatalogues::class];
        $compiled = MessageCatalogues::fromArray($artifact);
        $live = Catalogues::live();
        self::assertEquals($live, $compiled);

        $liveTranslator = new Translator($live, new Locale('en'), new NullLogger(), false);
        $compiledTranslator = new Translator($compiled, new Locale('en'), new NullLogger(), false);
        $parameters = ['count' => 21, 'length' => 21, 'min' => 21, 'max' => 21, 'name' => 'Ada', 'amount' => 1.5];
        $compared = 0;

        /** @var array<string, array<string, array<string, string>>> $locales */
        $locales = $data['package'];

        foreach ($locales as $tag => $domains) {
            foreach ($domains as $domain => $messages) {
                foreach (array_keys($messages) as $key) {
                    $locale = new Locale($tag);
                    self::assertSame(
                        $liveTranslator->translate($key, $parameters, $locale, $domain),
                        $compiledTranslator->translate($key, $parameters, $locale, $domain),
                    );
                    ++$compared;
                }
            }
        }

        self::assertGreaterThan(17 * 40, $compared);
    }
}
