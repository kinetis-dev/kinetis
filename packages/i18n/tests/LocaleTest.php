<?php

declare(strict_types=1);

namespace Kinetis\I18n\Tests;

use Kinetis\I18n\Exception\InvalidLocaleException;
use Kinetis\I18n\Locale;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LocaleTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function tags(): iterable
    {
        yield 'a language' => ['en', 'en', 'en'];
        yield 'an upper-case language' => ['EN', 'en', 'en'];
        yield 'a region, lower-case' => ['pt-br', 'pt-BR', 'pt'];
        yield 'an underscore spelling' => ['pt_BR', 'pt-BR', 'pt'];
        yield 'a script' => ['zh-hans', 'zh-Hans', 'zh'];
        yield 'a script and a region' => ['sr-latn-rs', 'sr-Latn-RS', 'sr'];
        yield 'a numeric region' => ['es-419', 'es-419', 'es'];
    }

    #[DataProvider('tags')]
    public function test_a_tag_is_canonicalised_to_its_directory_spelling(string $given, string $tag, string $language): void
    {
        $locale = new Locale($given);

        self::assertSame($tag, $locale->tag);
        self::assertSame($tag, (string) $locale);
        self::assertSame($language, $locale->language()->tag);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refused(): iterable
    {
        yield 'empty' => [''];
        yield 'a path' => ['../en'];
        yield 'a word' => ['english'];
        yield 'a wildcard' => ['*'];
        yield 'a variant' => ['de-DE-1996'];
        yield 'a private use subtag' => ['en-US-x-private'];
        yield 'whitespace inside' => ['en US'];
    }

    #[DataProvider('refused')]
    public function test_a_tag_outside_the_supported_form_is_refused(string $tag): void
    {
        $this->expectException(InvalidLocaleException::class);

        new Locale($tag);
    }

    public function test_two_spellings_of_one_tag_are_equal(): void
    {
        self::assertTrue(new Locale('pt_br')->equals(new Locale('PT-BR')));
        self::assertFalse(new Locale('pt')->equals(new Locale('pt-BR')));
    }
}
