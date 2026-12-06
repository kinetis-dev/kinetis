<?php

declare(strict_types=1);

namespace Kinetis\I18n\Tests\Fixtures;

use Kinetis\Cache\DiscoveryContext;
use Kinetis\I18n\Locale;
use Kinetis\I18n\MessageCatalogues;
use Kinetis\I18n\Translator;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/** The package's catalogues with the fixture project's on top, compiled live. */
final class Catalogues
{
    public const string PROJECT = __DIR__ . '/Project';

    public static function live(): MessageCatalogues
    {
        return MessageCatalogues::fromArray(MessageCatalogues::compile(new DiscoveryContext(self::PROJECT)));
    }

    public static function translator(
        string $default = 'en',
        ?LoggerInterface $logger = null,
        bool $warnOnMissing = false,
    ): Translator {
        return new Translator(self::live(), new Locale($default), $logger ?? new NullLogger(), $warnOnMissing);
    }
}
