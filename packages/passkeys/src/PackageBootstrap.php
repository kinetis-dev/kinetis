<?php

declare(strict_types=1);

namespace Kinetis\Passkeys;

use InvalidArgumentException;
use Kinetis\Config\Config;
use Kinetis\Container\AppScope;
use Kinetis\Container\PackageBootstrapInterface;
use Kinetis\Passkeys\Store\SqlPasskeyStore;
use Kinetis\Persistence\Contract\MysqlLink;
use Kinetis\Persistence\Contract\PostgresLink;
use Kinetis\Persistence\Contract\SqlLink;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Declared via `extra.kinetis`. Inert without `PASSKEY_RP_ID`. With it,
 * validates the `PASSKEY_*` settings at registration, so a bad origin or
 * TTL fails at boot, and binds the settings, a SqlPasskeyStore on the
 * `PASSKEY_DB_CONNECTION` link (the default connection when unset), built
 * at boot, and one PasskeyCeremonies. The application's own
 * `bootstrap.php` runs after this and still wins on any binding.
 */
final readonly class PackageBootstrap implements PackageBootstrapInterface
{
    #[\Override]
    public function register(AppScope $app, Config $config): void
    {
        $settings = PasskeySettings::fromConfig($config);

        if ($settings === null) {
            return;
        }

        $connection = $config->string('PASSKEY_DB_CONNECTION', 'default');

        $app->instance(PasskeySettings::class, $settings);
        $app->bind(
            PasskeyStoreInterface::class,
            static fn (ContainerInterface $container): SqlPasskeyStore => new SqlPasskeyStore(self::link($container, $connection)),
            eager: true,
        );
        $app->bind(
            PasskeyCeremonies::class,
            static function (ContainerInterface $container) use ($settings): PasskeyCeremonies {
                /** @var PasskeyStoreInterface $store */
                $store = $container->get(PasskeyStoreInterface::class);
                /** @var LoggerInterface $logger */
                $logger = $container->get(LoggerInterface::class);

                return new PasskeyCeremonies($settings, $store, $logger);
            },
        );
    }

    private static function link(ContainerInterface $container, string $connection): SqlLink
    {
        $id = "db.{$connection}";

        if ($container->has($id)) {
            $link = $container->get($id);

            if (!$link instanceof SqlLink) {
                throw new InvalidArgumentException(
                    "PASSKEY_DB_CONNECTION is \"{$connection}\", and \"{$id}\" is bound to "
                    . \get_debug_type($link) . ', which is not a ' . SqlLink::class . '.',
                );
            }

            return $link;
        }

        if ($connection !== 'default') {
            $key = 'DB_' . \strtoupper($connection) . '_CONNECTION';

            throw new InvalidArgumentException(
                "PASSKEY_DB_CONNECTION is \"{$connection}\", and nothing is bound as \"{$id}\"; set {$key} "
                . "so kinetis/database-bridge binds it, or bind \"{$id}\" in bootstrap.php.",
            );
        }

        foreach ([MysqlLink::class, PostgresLink::class] as $contract) {
            if ($container->has($contract)) {
                /** @var SqlLink */
                return $container->get($contract);
            }
        }

        throw new InvalidArgumentException(
            'kinetis/passkeys found no database binding; install kinetis/database-bridge and set DB_CONNECTION, '
            . 'or PASSKEY_DB_CONNECTION with its DB_<NAME>_CONNECTION, or bind PasskeyStoreInterface in bootstrap.php.',
        );
    }
}
