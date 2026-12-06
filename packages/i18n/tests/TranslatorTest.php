<?php

declare(strict_types=1);

namespace Kinetis\I18n\Tests;

use DateTimeImmutable;
use DateTimeZone;
use Kinetis\I18n\CurrentLocale;
use Kinetis\I18n\Exception\TranslationException;
use Kinetis\I18n\Locale;
use Kinetis\I18n\Tests\Fixtures\Catalogues;
use Kinetis\I18n\Tests\Fixtures\RecordingLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;

final class TranslatorTest extends TestCase
{
    public function test_parameters_are_icu_arguments_and_never_part_of_the_pattern(): void
    {
        $translator = Catalogues::translator();

        self::assertSame('Hello, {count, plural, other {x}}.', $translator->translate('greeting', ['name' => '{count, plural, other {x}}'], new Locale('en')));
        self::assertSame('Hallo, Ada.', $translator->translate('greeting', ['name' => 'Ada'], new Locale('de')));
    }

    public function test_a_key_falls_back_to_the_language_then_to_app_locale(): void
    {
        $translator = Catalogues::translator();

        self::assertSame('Olá, Ada.', $translator->translate('greeting', ['name' => 'Ada'], new Locale('pt-BR')));
        self::assertSame('Only in English.', $translator->translate('only_english', [], new Locale('pt-BR')));
    }

    /**
     * A fallback message is formatted in the locale whose catalogue
     * supplied it: German has no "only_english", and APP_LOCALE de
     * leaves the English sentence to English rules.
     */
    public function test_a_message_is_formatted_in_the_locale_that_supplied_it(): void
    {
        $translator = Catalogues::translator();

        self::assertSame('Betrag: 1.234,5', $translator->translate('amount', ['amount' => 1234.5], new Locale('de')));
        self::assertSame('Amount: 1,234.5', $translator->translate('amount', ['amount' => 1234.5], new Locale('ja')));
    }

    public function test_plural_select_ordinal_and_date_arguments_format(): void
    {
        $translator = Catalogues::translator();
        $en = new Locale('en');

        self::assertSame('1 message', $translator->translate('inbox', ['count' => 1], $en));
        self::assertSame('2 Nachrichten', $translator->translate('inbox', ['count' => 2], new Locale('de')));
        self::assertSame('22nd', $translator->translate('place', ['place' => 22], $en));
        self::assertSame(
            'Due Dec 24, 2026',
            $translator->translate('due', ['when' => new DateTimeImmutable('2026-12-24 12:00', new DateTimeZone('UTC'))], $en),
        );
    }

    /**
     * ICU prints true as "1", false and null as nothing, and an array as
     * "Array"; the Translator passes their JSON spellings and joins a list.
     */
    public function test_bool_null_and_list_parameters_have_one_documented_spelling(): void
    {
        self::assertSame(
            'on=true off=false none=null tags=a, 2, 1.5, true, null',
            Catalogues::translator()->translate(
                'flags',
                ['on' => true, 'off' => false, 'none' => null, 'tags' => ['a', 2, 1.5, true, null]],
                new Locale('en'),
            ),
        );
    }

    /**
     * @return iterable<string, array{string, int, string}>
     */
    public static function plurals(): iterable
    {
        yield 'pl one' => ['pl', 1, 'musi mieć co najmniej 1 znak.'];
        yield 'pl few' => ['pl', 2, 'musi mieć co najmniej 2 znaki.'];
        yield 'pl many' => ['pl', 5, 'musi mieć co najmniej 5 znaków.'];
        yield 'pl many at 21' => ['pl', 21, 'musi mieć co najmniej 21 znaków.'];
        yield 'pl few at 22' => ['pl', 22, 'musi mieć co najmniej 22 znaki.'];
        yield 'ar zero' => ['ar', 0, 'يجب ألا يقل طوله عن 0 حرف.'];
        yield 'ar one' => ['ar', 1, 'يجب ألا يقل طوله عن حرف واحد.'];
        yield 'ar two' => ['ar', 2, 'يجب ألا يقل طوله عن حرفين.'];
        yield 'ar few' => ['ar', 5, 'يجب ألا يقل طوله عن 5 أحرف.'];
        yield 'ar many' => ['ar', 21, 'يجب ألا يقل طوله عن 21 حرفًا.'];
        yield 'ar other' => ['ar', 100, 'يجب ألا يقل طوله عن 100 حرف.'];
    }

    #[DataProvider('plurals')]
    public function test_polish_and_arabic_select_their_own_plural_forms(string $locale, int $length, string $expected): void
    {
        self::assertSame(
            $expected,
            Catalogues::translator()->translate('min_length', ['length' => $length], new Locale($locale), 'validation'),
        );
    }

    public function test_a_missing_key_returns_the_key_and_warns_only_when_asked_to(): void
    {
        $quiet = new RecordingLogger();
        $loud = new RecordingLogger();

        self::assertSame('nowhere', Catalogues::translator(logger: $quiet)->translate('nowhere', [], new Locale('de')));
        self::assertSame('nowhere', Catalogues::translator(logger: $loud, warnOnMissing: true)->translate('nowhere', [], new Locale('de')));

        self::assertSame([], $quiet->records);
        self::assertCount(1, $loud->records);
        self::assertSame(LogLevel::WARNING, $loud->records[0]['level']);
        self::assertSame(['key' => 'nowhere', 'domain' => 'messages', 'locale' => 'de'], $loud->records[0]['context']);
    }

    public function test_translate_or_null_answers_a_miss_with_null_and_never_warns(): void
    {
        $logger = new RecordingLogger();
        $translator = Catalogues::translator(logger: $logger, warnOnMissing: true);
        $current = new CurrentLocale(new Locale('pt-BR'), $translator);

        self::assertNull($translator->translateOrNull('nowhere', [], new Locale('de')));
        self::assertNull($current->tOrNull('nowhere'));
        self::assertNull($current->tOrNull('greeting', ['name' => 'Ada'], 'validation'));
        self::assertSame([], $logger->records);
    }

    public function test_translate_or_null_formats_a_key_only_a_fallback_locale_defines(): void
    {
        $translator = Catalogues::translator();
        $current = new CurrentLocale(new Locale('pt-BR'), $translator);

        self::assertSame('Only in English.', $translator->translateOrNull('only_english', [], new Locale('pt-BR')));
        self::assertSame('Olá, Ada.', $current->tOrNull('greeting', ['name' => 'Ada']));
        self::assertSame('2 messages', $current->tOrNull('inbox', ['count' => 2]));
    }

    public function test_a_parameter_a_pattern_cannot_take_is_a_translation_exception(): void
    {
        $this->expectException(TranslationException::class);

        Catalogues::translator()->translate('due', ['when' => 'tomorrow'], new Locale('en'));
    }
}
