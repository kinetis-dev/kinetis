<?php

declare(strict_types=1);

namespace Kinetis\Passkeys;

/**
 * The one rule for a passkey's display name, shared by register() and
 * the store's rename(): 1 to 255 characters of valid UTF-8, the width of
 * the `name` column.
 *
 * @internal
 */
final class PasskeyName
{
    public const int MAX_LENGTH = 255;

    public static function isValid(string $name): bool
    {
        return $name !== '' && \mb_check_encoding($name, 'UTF-8') && \mb_strlen($name, 'UTF-8') <= self::MAX_LENGTH;
    }
}
