<?php

declare(strict_types=1);

namespace Kinetis\I18n;

use Kinetis\Config\Config;
use Kinetis\I18n\Exception\InvalidLocaleException;

/**
 * APP_LOCALE and APP_LOCALES, and the choice among them an
 * Accept-Language header makes. Bound once on the application scope by
 * this package's bootstrap, which refuses a configuration whose default is
 * not among the supported locales.
 *
 * The header is read in order of quality, ties in the order written. Each
 * range is matched against APP_LOCALES with `\Locale::lookup()`, which
 * drops subtags from the end until one matches, case-insensitively:
 * `pt-PT` selects `pt`, `de-AT` selects `de`, `pt-br` selects `pt-BR`. It
 * does not add subtags, so `zh-CN` does not select `zh-Hans`. `*` selects
 * APP_LOCALE, or the first supported locale the header has not refused. A
 * range with `q=0` refuses every supported locale it names or prefixes, so
 * `fr;q=0` refuses `fr` and `fr-CA`. A header longer than
 * {@see self::MAX_HEADER_LENGTH} bytes is ignored, and only its first
 * {@see self::MAX_ENTRIES} entries are read. A malformed entry is skipped.
 * With no match the answer is APP_LOCALE.
 */
final readonly class LocaleNegotiator
{
    public const int MAX_HEADER_LENGTH = 1024;

    public const int MAX_ENTRIES = 32;

    private const int MAX_RANGE_LENGTH = 156;

    private const string ENTRY_PATTERN = '/^(\*|[A-Za-z]{1,8}(?:-[A-Za-z0-9]{1,8})*)\s*(?:;\s*q\s*=\s*(0(?:\.[0-9]{0,3})?|1(?:\.0{0,3})?))?$/';

    /**
     * @param list<Locale> $supported every locale negotiation may select,
     *        the default among them
     */
    public function __construct(
        public Locale $default,
        public array $supported,
    ) {
        $tags = array_map(static fn (Locale $locale): string => $locale->tag, $supported);

        if (!in_array($default->tag, $tags, true)) {
            throw InvalidLocaleException::defaultNotSupported($default->tag, implode(',', $tags));
        }
    }

    /**
     * APP_LOCALE, `en` when unset, and APP_LOCALES, a comma-separated list
     * that is APP_LOCALE alone when unset.
     *
     * @throws InvalidLocaleException
     */
    public static function fromConfig(Config $config): self
    {
        $default = new Locale($config->string('APP_LOCALE', 'en'));
        $supported = [];

        foreach (explode(',', $config->string('APP_LOCALES', $default->tag)) as $tag) {
            if (trim($tag) !== '') {
                $locale = new Locale(trim($tag));
                $supported[$locale->tag] = $locale;
            }
        }

        return new self($default, array_values($supported));
    }

    public function negotiate(string $acceptLanguage): Locale
    {
        if (strlen($acceptLanguage) > self::MAX_HEADER_LENGTH) {
            return $this->default;
        }

        $ranges = [];
        $refused = [];

        foreach (array_slice(explode(',', $acceptLanguage), 0, self::MAX_ENTRIES) as $entry) {
            if (preg_match(self::ENTRY_PATTERN, trim($entry), $match) !== 1) {
                continue;
            }

            $quality = (float) ($match[2] ?? '1');

            if ($quality > 0.0) {
                $ranges[] = [$match[1], $quality];
            } elseif ($match[1] !== '*') {
                $refused[] = strtolower($match[1]);
            }
        }

        // usort() is stable, so equal qualities keep the header's order.
        usort($ranges, static fn (array $a, array $b): int => $b[1] <=> $a[1]);

        $acceptable = $this->acceptable($refused);

        foreach ($ranges as [$range]) {
            $match = $range === '*' ? $this->wildcard($acceptable) : $this->lookup($acceptable, $range);

            if ($match !== null) {
                return $match;
            }
        }

        return $this->default;
    }

    /**
     * @param list<string> $refused lowercased ranges given q=0
     * @return array<string, Locale> keyed by tag
     */
    private function acceptable(array $refused): array
    {
        $acceptable = [];

        foreach ($this->supported as $locale) {
            $tag = strtolower($locale->tag);

            foreach ($refused as $range) {
                if ($tag === $range || str_starts_with($tag, "{$range}-")) {
                    continue 2;
                }
            }

            $acceptable[$locale->tag] = $locale;
        }

        return $acceptable;
    }

    /**
     * @param array<string, Locale> $acceptable
     */
    private function wildcard(array $acceptable): ?Locale
    {
        return $acceptable[$this->default->tag] ?? (array_values($acceptable)[0] ?? null);
    }

    /**
     * @param array<string, Locale> $acceptable
     */
    private function lookup(array $acceptable, string $range): ?Locale
    {
        // intl refuses a locale longer than ICU's ULOC_FULLNAME_CAPACITY - 1
        // bytes, and raises an IntlException under intl.use_exceptions.
        if ($acceptable === [] || strlen($range) > self::MAX_RANGE_LENGTH) {
            return null;
        }

        $tag = \Locale::lookup(array_keys($acceptable), $range, false, '');

        return $tag === null || $tag === '' ? null : ($acceptable[$tag] ?? null);
    }
}
