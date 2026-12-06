<?php

declare(strict_types=1);

namespace Kinetis\I18n\Exception;

use InvalidArgumentException;

/**
 * A locale tag outside the supported form, or an APP_LOCALE and
 * APP_LOCALES pair that names no usable set.
 */
final class InvalidLocaleException extends InvalidArgumentException
{
    public static function tag(string $tag): self
    {
        return new self(
            "\"{$tag}\" is not a supported locale tag. Use a language with an optional script and region, "
            . 'such as en, pt-BR or zh-Hans.',
        );
    }

    public static function defaultNotSupported(string $default, string $supported): self
    {
        return new self(
            "APP_LOCALE \"{$default}\" is not among APP_LOCALES \"{$supported}\". The default locale is the last "
            . 'fallback, so negotiation must be able to select it too.',
        );
    }
}
