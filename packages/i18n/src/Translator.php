<?php

declare(strict_types=1);

namespace Kinetis\I18n;

use Kinetis\I18n\Exception\TranslationException;
use Kinetis\Validation\Violation;
use MessageFormatter;
use Psr\Log\LoggerInterface;

/**
 * Formats catalogue messages for an explicit locale. Bound once on the
 * application scope; it holds no locale and nothing a request sets, so
 * code outside a request (a queued mail, an MCP tool) uses it as is.
 *
 * A key is looked up in the requested locale, then in its language
 * (`pt` for `pt-BR`), then in APP_LOCALE. The message is formatted in the
 * locale whose catalogue supplied it, so a fallback sentence keeps its
 * own language's plural rules and number format. A key no catalogue
 * defines makes {@see self::translate()} return the key itself, and in
 * development log a warning; {@see self::translateOrNull()} returns null
 * and logs nothing.
 *
 * Parameters are ICU arguments, never spliced into the pattern; see
 * {@see self::arguments()} for how each value is passed. One
 * MessageFormatter is kept per locale, domain and key that was actually
 * formatted, so the set is bounded by the catalogues' size.
 */
final class Translator
{
    private const string VALIDATION = 'validation';

    /**
     * Keyed by source, locale, domain and key. The source separates the
     * merged catalogue from this package's own English messages, which
     * validation translation compares against.
     *
     * @var array<string, MessageFormatter>
     */
    private array $formatters = [];

    public function __construct(
        private readonly MessageCatalogues $catalogues,
        private readonly Locale $default,
        private readonly LoggerInterface $logger,
        private readonly bool $warnOnMissing,
    ) {}

    /**
     * @param array<string, mixed> $parameters ICU arguments by name
     * @throws TranslationException when the message cannot be formatted
     *         with these parameters
     */
    public function translate(string $key, array $parameters, Locale $locale, string $domain = 'messages'): string
    {
        $message = $this->translateOrNull($key, $parameters, $locale, $domain);

        if ($message !== null) {
            return $message;
        }

        if ($this->warnOnMissing) {
            $this->logger->warning('Missing translation for "{key}" in domain "{domain}" for locale {locale}.', [
                'key' => $key,
                'domain' => $domain,
                'locale' => $locale->tag,
            ]);
        }

        return $key;
    }

    /**
     * The message from the first locale of the lookup that defines the
     * key, or null when none does. A miss is an answer here, never logged.
     *
     * @param array<string, mixed> $parameters ICU arguments by name
     * @throws TranslationException when the message cannot be formatted
     *         with these parameters
     */
    public function translateOrNull(string $key, array $parameters, Locale $locale, string $domain = 'messages'): ?string
    {
        foreach ($this->fallbacks($locale) as $candidate) {
            $pattern = $this->catalogues->pattern($candidate, $domain, $key);

            if ($pattern !== null) {
                return $this->format($candidate, $domain, $key, $pattern, $parameters);
            }
        }

        return null;
    }

    /**
     * The violation with its message in $locale, or unchanged.
     *
     * A message is replaced only when the `validation` domain has a key
     * for the violation's code, and either the project's or an installed
     * package's catalogue defines that key in one of the locales a lookup
     * tries, or the message is exactly the framework's English sentence
     * for that code and those parameters, which this package's English
     * catalogue reproduces. A message the application wrote itself under a
     * built-in code differs from that sentence and is kept, and so is a
     * message whose parameters the pattern cannot format. The code, path
     * and parameters never change.
     */
    public function translateViolation(Violation $violation, Locale $locale): Violation
    {
        $chain = $this->fallbacks($locale);

        try {
            if (!$this->installedOrProjectDefinesAny($chain, $violation->code) && !$this->isEnglishRendering($violation)) {
                return $violation;
            }

            foreach ($chain as $candidate) {
                $pattern = $this->catalogues->pattern($candidate, self::VALIDATION, $violation->code);

                if ($pattern !== null) {
                    $message = $this->format($candidate, self::VALIDATION, $violation->code, $pattern, $violation->parameters);

                    return new Violation($violation->path, $violation->code, $message, $violation->parameters);
                }
            }
        } catch (TranslationException) {
            // Parameters a pattern cannot take come from a violation the
            // application built; its own message is still a valid answer.
        }

        return $violation;
    }

    /**
     * @param list<Locale> $chain
     */
    private function installedOrProjectDefinesAny(array $chain, string $code): bool
    {
        foreach ($chain as $candidate) {
            if ($this->catalogues->installedOrProjectDefines($candidate, self::VALIDATION, $code)) {
                return true;
            }
        }

        return false;
    }

    private function isEnglishRendering(Violation $violation): bool
    {
        $english = new Locale('en');
        $pattern = $this->catalogues->packagePattern($english, self::VALIDATION, $violation->code);

        return $pattern !== null
            && $this->format($english, self::VALIDATION, $violation->code, $pattern, $violation->parameters, 'package')
                === $violation->message;
    }

    /**
     * The locales a lookup for $locale tries, in order and without
     * repeats.
     *
     * @return list<Locale>
     */
    private function fallbacks(Locale $locale): array
    {
        $chain = [];

        foreach ([$locale, $locale->language(), $this->default] as $candidate) {
            $chain[$candidate->tag] = $candidate;
        }

        return array_values($chain);
    }

    /**
     * How each parameter reaches ICU, decided here and nowhere else:
     *
     * - an int or float passes as a number, so `plural`, `number` and
     *   `select` see it as one; an argument written without a type, such
     *   as `{count}`, prints it the way PHP's own string conversion does;
     * - a string passes as is;
     * - a bool becomes `true` or `false`, and null becomes `null`, the
     *   JSON spellings a client sent (ICU itself would print `1` for true
     *   and nothing for false or null);
     * - a list becomes its elements under these same rules, joined with
     *   ", " (ICU would print `Array`);
     * - a DateTimeInterface passes as is, for `date` and `time` arguments.
     *
     * @param array<string, mixed> $parameters
     * @return array<string, mixed>
     */
    private static function arguments(array $parameters): array
    {
        $arguments = [];

        foreach ($parameters as $name => $value) {
            $arguments[$name] = match (true) {
                is_array($value) => implode(', ', array_map(self::scalar(...), array_values($value))),
                is_bool($value), $value === null => self::scalar($value),
                default => $value,
            };
        }

        return $arguments;
    }

    private static function scalar(mixed $value): string
    {
        return match (true) {
            $value === true => 'true',
            $value === false => 'false',
            $value === null => 'null',
            is_scalar($value) => (string) $value,
            default => get_debug_type($value),
        };
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function format(
        Locale $locale,
        string $domain,
        string $key,
        string $pattern,
        array $parameters,
        string $source = 'merged',
    ): string {
        $formatter = $this->formatters["{$source}\0{$locale->tag}\0{$domain}\0{$key}"]
            ??= new MessageFormatter($locale->tag, $pattern);
        $formatted = $formatter->format(self::arguments($parameters));

        if ($formatted === false) {
            throw TranslationException::format($locale->tag, $domain, $key, $formatter->getErrorMessage());
        }

        return $formatted;
    }
}
