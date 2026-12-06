<?php

declare(strict_types=1);

namespace Kinetis\I18n\Exception;

use RuntimeException;
use Throwable;

/**
 * A catalogue file the build cannot use: a locale directory or domain
 * file named outside the supported form, a file that does not return a
 * flat map of string keys to string messages, or a message that is not a
 * valid ICU pattern.
 */
final class InvalidCatalogueException extends RuntimeException
{
    public static function file(string $path, string $reason, ?Throwable $previous = null): self
    {
        return new self("Catalogue {$path}: {$reason}", previous: $previous);
    }
}
