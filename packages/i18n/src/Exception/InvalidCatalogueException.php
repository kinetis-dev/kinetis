<?php

declare(strict_types=1);

namespace Kinetis\I18n\Exception;

use RuntimeException;
use Throwable;

/**
 * A catalogue file the build cannot use: a locale directory or domain
 * file named outside the supported form, a file that does not return a
 * flat map of string keys to string messages, a message that is not a
 * valid ICU pattern, or a key two installed packages both define.
 */
final class InvalidCatalogueException extends RuntimeException
{
    public static function file(string $path, string $reason, ?Throwable $previous = null): self
    {
        return new self("Catalogue {$path}: {$reason}", previous: $previous);
    }

    public static function duplicateKey(string $first, string $second, string $locale, string $domain, string $key): self
    {
        return new self(
            "Packages \"{$first}\" and \"{$second}\" both define \"{$key}\" in domain \"{$domain}\" for locale {$locale}."
            . ' A package names its keys in its own domain; the project\'s lang/ overrides a package key.',
        );
    }
}
