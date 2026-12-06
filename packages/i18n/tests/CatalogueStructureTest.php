<?php

declare(strict_types=1);

namespace Kinetis\I18n\Tests;

use Kinetis\Cache\DiscoveryContext;
use Kinetis\I18n\Locale;
use Kinetis\I18n\MessageCatalogues;
use Kinetis\I18n\Tests\Fixtures\FrameworkViolations;
use Kinetis\I18n\Tests\Fixtures\IcuArguments;
use Kinetis\I18n\Translator;
use Kinetis\Validation\Hydrator;
use Kinetis\Validation\Violation;
use MessageFormatter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionClass;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * The shipped `validation` catalogues against the framework that raises
 * the violations they translate.
 *
 * The English catalogue reproduces the framework's own sentences, which
 * is how validation translation recognises a built-in message; every
 * other locale has exactly its keys, compiles, uses only the parameters
 * its code carries, and formats every count without error.
 */
final class CatalogueStructureTest extends TestCase
{
    private const string LANG = __DIR__ . '/../lang';

    /** Counts whose plural categories differ across the shipped locales. */
    private const array COUNTS = [0, 1, 2, 5, 21];

    /**
     * @return iterable<string, array{string}>
     */
    public static function locales(): iterable
    {
        foreach (self::catalogueLocales() as $locale) {
            yield $locale => [$locale];
        }
    }

    public function test_the_sixteen_locales_and_english_are_shipped(): void
    {
        self::assertSame(
            ['ar', 'de', 'en', 'es', 'fr', 'he', 'it', 'ja', 'ko', 'nl', 'pl', 'pt', 'pt-BR', 'ru', 'tr', 'uk', 'zh-Hans'],
            self::catalogueLocales(),
        );
    }

    /**
     * Every code a framework source file builds a Violation with is a key
     * of the English catalogue, and every key is such a code: a code
     * added to the framework without a catalogue entry fails here.
     */
    public function test_the_english_keys_are_exactly_the_framework_codes(): void
    {
        $keys = array_keys(self::messages('en'));
        sort($keys);

        self::assertSame(self::frameworkCodes(), $keys);
    }

    public function test_the_framework_violations_cover_every_code(): void
    {
        $codes = array_values(array_unique(array_map(
            static fn (Violation $violation): string => $violation->code,
            FrameworkViolations::all(),
        )));
        sort($codes);

        self::assertSame(self::frameworkCodes(), $codes);
    }

    /**
     * The sentence validation translation compares a violation's message
     * with is the framework's own, character for character, for every
     * code and every parameter value the fixture raises.
     */
    public function test_the_english_catalogue_renders_each_framework_message(): void
    {
        $translator = self::translator();

        foreach (FrameworkViolations::all() as $violation) {
            self::assertSame(
                $violation->message,
                $translator->translate($violation->code, $violation->parameters, new Locale('en'), 'validation'),
                "code {$violation->code} with " . json_encode($violation->parameters),
            );
        }
    }

    #[DataProvider('locales')]
    public function test_a_locale_defines_exactly_the_english_keys(string $locale): void
    {
        $english = array_keys(self::messages('en'));
        $keys = array_keys(self::messages($locale));
        sort($english);
        sort($keys);

        self::assertSame($english, $keys);
    }

    #[DataProvider('locales')]
    public function test_every_pattern_compiles_and_uses_only_its_codes_parameters(string $locale): void
    {
        $parameters = self::parametersByCode();

        foreach (self::messages($locale) as $code => $pattern) {
            new MessageFormatter($locale, $pattern);

            self::assertSame(
                [],
                array_values(array_diff(IcuArguments::of($pattern), $parameters[$code])),
                "{$locale} {$code} references a parameter its code does not carry",
            );
        }
    }

    #[DataProvider('locales')]
    public function test_every_message_formats_every_sample(string $locale): void
    {
        $translator = self::translator();
        $plural = ['min_length' => 'length', 'max_length' => 'length', 'min_items' => 'count', 'max_items' => 'count',
            'file_too_small' => 'min', 'file_too_large' => 'max'];

        foreach (FrameworkViolations::all() as $violation) {
            $samples = [$violation->parameters];

            if (isset($plural[$violation->code])) {
                foreach (self::COUNTS as $count) {
                    $samples[] = [...$violation->parameters, $plural[$violation->code] => $count];
                }
            }

            foreach ($samples as $sample) {
                $message = $translator->translate($violation->code, $sample, new Locale($locale), 'validation');

                self::assertNotSame('', $message);
                self::assertNotSame($violation->code, $message, "{$locale} has no {$violation->code}");
            }
        }
    }

    public function test_the_plural_codes_use_icu_plural_in_every_locale(): void
    {
        foreach (self::catalogueLocales() as $locale) {
            $messages = self::messages($locale);

            foreach (['min_length', 'max_length', 'min_items', 'max_items', 'file_too_small', 'file_too_large'] as $code) {
                self::assertStringContainsString(', plural,', $messages[$code], "{$locale} {$code}");
            }
        }
    }

    /**
     * @return list<string>
     */
    private static function catalogueLocales(): array
    {
        $locales = array_map(basename(...), glob(self::LANG . '/*', GLOB_ONLYDIR) ?: []);
        sort($locales);

        return $locales;
    }

    /**
     * @return array<string, string>
     */
    private static function messages(string $locale): array
    {
        /** @var array<string, string> */
        return require self::LANG . "/{$locale}/validation.php";
    }

    /**
     * @return array<string, list<string>>
     */
    private static function parametersByCode(): array
    {
        $parameters = [];

        foreach (FrameworkViolations::all() as $violation) {
            $parameters[$violation->code] = array_values(array_unique([
                ...$parameters[$violation->code] ?? [],
                ...array_keys($violation->parameters),
            ]));
        }

        return $parameters;
    }

    /**
     * Every code literal or Hydrator code constant passed to a Violation
     * constructor anywhere in the framework's validation sources.
     *
     * @return list<string>
     */
    private static function frameworkCodes(): array
    {
        $directory = dirname((string) new ReflectionClass(Violation::class)->getFileName());
        $constants = new ReflectionClass(Hydrator::class)->getConstants();
        $codes = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory)) as $file) {
            if (!str_ends_with((string) $file, '.php')) {
                continue;
            }

            preg_match_all(
                "/new Violation\\(\\s*[^,]+,\\s*(?:'([a-z_]+)'|self::(CODE_[A-Z_]+))/",
                (string) file_get_contents((string) $file),
                $matches,
                PREG_SET_ORDER,
            );

            foreach ($matches as $match) {
                $codes[] = ($match[1] ?? '') !== '' ? $match[1] : (string) $constants[$match[2]];
            }
        }

        $codes = array_values(array_unique($codes));
        sort($codes);

        return $codes;
    }

    private static function translator(): Translator
    {
        return new Translator(
            MessageCatalogues::fromArray(MessageCatalogues::compile(new DiscoveryContext(sys_get_temp_dir() . '/kinetis-i18n-no-project'))),
            new Locale('en'),
            new NullLogger(),
            false,
        );
    }
}
