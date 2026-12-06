<?php

declare(strict_types=1);

namespace Kinetis\I18n\Exception;

use RuntimeException;

/**
 * A message that could not be formatted with the parameters given, such
 * as a string where a plural argument needs a number. This is a defect in
 * the calling code or the catalogue, not a missing translation.
 */
final class TranslationException extends RuntimeException
{
    public static function format(string $locale, string $domain, string $key, string $reason): self
    {
        return new self("Message \"{$key}\" in domain \"{$domain}\" for locale {$locale} could not be formatted: {$reason}");
    }
}
