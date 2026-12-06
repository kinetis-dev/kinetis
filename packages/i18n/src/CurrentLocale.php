<?php

declare(strict_types=1);

namespace Kinetis\I18n;

/**
 * The locale of the unit of work in hand, and a shortcut that translates
 * into it.
 *
 * Request-scoped: every request scope holds its own, APP_LOCALE until
 * {@see Middleware\LocaleMiddleware} replaces it with the negotiated one.
 * Nothing process-wide holds a locale, so a streamed response that
 * outlives its request keeps its own while the next request runs.
 * Controllers pass it, or what it translated, into view data.
 */
final readonly class CurrentLocale
{
    public function __construct(
        public Locale $locale,
        private Translator $translator,
    ) {}

    /**
     * @param array<string, mixed> $parameters ICU arguments by name
     */
    public function t(string $key, array $parameters = [], string $domain = 'messages'): string
    {
        return $this->translator->translate($key, $parameters, $this->locale, $domain);
    }

    /**
     * The message, or null when no locale of the lookup defines the key.
     *
     * @param array<string, mixed> $parameters ICU arguments by name
     */
    public function tOrNull(string $key, array $parameters = [], string $domain = 'messages'): ?string
    {
        return $this->translator->translateOrNull($key, $parameters, $this->locale, $domain);
    }
}
