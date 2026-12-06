<?php

declare(strict_types=1);

namespace Kinetis\I18n\Tests;

use Kinetis\Config\Config;
use Kinetis\I18n\Exception\InvalidLocaleException;
use Kinetis\I18n\LocaleNegotiator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LocaleNegotiatorTest extends TestCase
{
    private static function negotiator(): LocaleNegotiator
    {
        return LocaleNegotiator::fromConfig(new Config(['APP_LOCALE' => 'en', 'APP_LOCALES' => 'en, de, fr, pt, pt-BR, zh-Hans']));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function headers(): iterable
    {
        yield 'no header' => ['', 'en'];
        yield 'exact match' => ['de', 'de'];
        yield 'highest quality wins' => ['fr;q=0.5, de;q=0.9', 'de'];
        yield 'equal qualities keep header order' => ['fr;q=0.8, de;q=0.8', 'fr'];
        yield 'implicit q=1 beats explicit lower' => ['de;q=0.9, fr', 'fr'];
        yield 'unsupported tags fall to APP_LOCALE' => ['xx, yy-ZZ', 'en'];
        yield 'unsupported then supported' => ['xx, de;q=0.1', 'de'];
        yield 'region falls back to its language' => ['de-AT', 'de'];
        yield 'portuguese region falls back' => ['pt-PT', 'pt'];
        yield 'case-insensitive region match' => ['pt-br', 'pt-BR'];
        yield 'script without region' => ['zh-Hans-CN', 'zh-Hans'];
        yield 'no subtag is added' => ['zh-CN', 'en'];
        yield 'wildcard selects APP_LOCALE' => ['xx, *;q=0.5', 'en'];
        yield 'wildcard skips a refused default' => ['en;q=0, *', 'de'];
        yield 'q=0 refuses a locale' => ['de;q=0, fr;q=0.1', 'fr'];
        yield 'q=0 refuses its region variants' => ['pt;q=0, pt-BR, de;q=0.5', 'de'];
        yield 'everything refused' => ['de;q=0, fr;q=0', 'en'];
        yield 'malformed entries are skipped' => ['de;q=2, fr;q=abc, ;;, pt', 'pt'];
        yield 'whitespace is tolerated' => [' fr ; q = 0.7 , de;q=0.3', 'fr'];
    }

    #[DataProvider('headers')]
    public function test_accept_language_selects_among_app_locales(string $header, string $expected): void
    {
        self::assertSame($expected, self::negotiator()->negotiate($header)->tag);
    }

    public function test_an_oversized_header_is_ignored(): void
    {
        $header = 'de, ' . str_repeat('x', LocaleNegotiator::MAX_HEADER_LENGTH);

        self::assertSame('en', self::negotiator()->negotiate($header)->tag);
        self::assertSame('de', self::negotiator()->negotiate(substr($header, 0, LocaleNegotiator::MAX_HEADER_LENGTH))->tag);
    }

    public function test_a_range_longer_than_intl_accepts_is_skipped(): void
    {
        $range = 'de' . str_repeat('-abcdefgh', 20);

        self::assertGreaterThan(156, strlen($range));

        $previous = ini_set('intl.use_exceptions', '1');

        try {
            self::assertSame('fr', self::negotiator()->negotiate("{$range}, fr;q=0.5")->tag);
        } finally {
            ini_set('intl.use_exceptions', (string) $previous);
        }
    }

    public function test_only_the_first_entries_are_read(): void
    {
        $filler = implode(',', array_fill(0, LocaleNegotiator::MAX_ENTRIES, 'xx'));

        self::assertSame('en', self::negotiator()->negotiate("{$filler},de")->tag);
        self::assertSame('de', self::negotiator()->negotiate(substr($filler, 3) . ',de')->tag);
    }

    public function test_unset_configuration_supports_only_english(): void
    {
        $negotiator = LocaleNegotiator::fromConfig(new Config([]));

        self::assertSame('en', $negotiator->default->tag);
        self::assertSame(['en'], array_map(static fn ($locale): string => $locale->tag, $negotiator->supported));
        self::assertSame('en', $negotiator->negotiate('de')->tag);
    }

    public function test_app_locales_defaults_to_app_locale_and_canonicalises(): void
    {
        $negotiator = LocaleNegotiator::fromConfig(new Config(['APP_LOCALE' => 'pt_br']));

        self::assertSame('pt-BR', $negotiator->default->tag);
        self::assertSame(['pt-BR'], array_map(static fn ($locale): string => $locale->tag, $negotiator->supported));
    }

    public function test_a_default_outside_app_locales_is_refused(): void
    {
        $this->expectException(InvalidLocaleException::class);
        $this->expectExceptionMessage('APP_LOCALE "fr" is not among APP_LOCALES "en,de"');

        LocaleNegotiator::fromConfig(new Config(['APP_LOCALE' => 'fr', 'APP_LOCALES' => 'en,de']));
    }
}
