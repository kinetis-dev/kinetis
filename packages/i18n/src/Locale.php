<?php

declare(strict_types=1);

namespace Kinetis\I18n;

use Kinetis\I18n\Exception\InvalidLocaleException;

/**
 * A BCP 47 language tag limited to a language, an optional script and an
 * optional region: `en`, `pt-BR`, `zh-Hans`, `sr-Latn-RS`.
 *
 * The tag is canonicalised through ext-intl and spelled with hyphens,
 * which is also the catalogue directory name: `pt_br` and `PT-br` both
 * become `pt-BR` and read `lang/pt-BR/`. Variants, extensions and private
 * use subtags are refused, so a tag is always safe as a directory name.
 */
final readonly class Locale
{
    private const string PATTERN = '/^[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-(?:[A-Z]{2}|[0-9]{3}))?$/';

    public string $tag;

    /**
     * @throws InvalidLocaleException for a tag outside the supported form
     */
    public function __construct(string $tag)
    {
        $canonical = trim($tag) === '' ? '' : str_replace('_', '-', \Locale::canonicalize($tag) ?? '');

        if (preg_match(self::PATTERN, $canonical) !== 1) {
            throw InvalidLocaleException::tag($tag);
        }

        $this->tag = $canonical;
    }

    /**
     * The language alone, `pt` for `pt-BR` and `zh` for `zh-Hans`, or
     * this locale when it names only a language.
     */
    public function language(): self
    {
        $language = strstr($this->tag, '-', true);

        return $language === false ? $this : new self($language);
    }

    public function equals(self $other): bool
    {
        return $this->tag === $other->tag;
    }

    #[\Override]
    public function __toString(): string
    {
        return $this->tag;
    }
}
