<?php

declare(strict_types=1);

namespace Kinetis\Encryption;

use Kinetis\Config\Config;
use Kinetis\Container\AppScope;
use Kinetis\Container\PackageBootstrapInterface;

/**
 * Declared via `extra.kinetis`: binds the one Encrypter the process uses
 * when `ENCRYPTION_KEY` is set, so a malformed key fails at boot rather
 * than at the first encryption. Without `ENCRYPTION_KEY` nothing is
 * bound. The application's own `bootstrap.php` runs after this and still
 * wins on the binding.
 */
final readonly class PackageBootstrap implements PackageBootstrapInterface
{
    #[\Override]
    public function register(AppScope $app, Config $config): void
    {
        $encrypter = Encrypter::fromConfig($config);

        if ($encrypter !== null) {
            $app->instance(Encrypter::class, $encrypter);
        }
    }
}
