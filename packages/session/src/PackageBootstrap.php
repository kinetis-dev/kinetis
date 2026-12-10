<?php

declare(strict_types=1);

namespace Kinetis\Session;

use Kinetis\Config\Config;
use Kinetis\Container\AppScope;
use Kinetis\Container\PackageBootstrapInterface;
use Kinetis\Session\Exception\SessionException;
use Kinetis\Session\Store\FileSessionStore;
use Kinetis\Session\Store\RedisSessionStore;
use Kinetis\Session\Store\SqlSessionStore;
use Kinetis\SimpleCache\RedisSimpleCache;
use Psr\Container\ContainerInterface;
use Psr\SimpleCache\CacheInterface;

/**
 * Declared via `extra.kinetis`: with `SESSION_DRIVER` set, binds
 * {@see SessionStoreInterface} so {@see Middleware\SessionMiddleware}
 * autowires with nothing else to register. Unset means inert, the same
 * convention as kinetis/database-bridge's own bootstrap and DB_CONNECTION.
 *
 * The bindings are factories, never resolved here: the `redis` driver
 * consumes the CacheInterface binding AppScope::boot() registers, and the
 * `sql` driver the link kinetis/database-bridge's bootstrap or the
 * application's bootstrap.php binds, neither of which need exist yet at
 * package-bootstrap time. The `sql` store is bound eagerly, so
 * AppScope::boot() builds it, and opens its link, after every bootstrap
 * and before the first unit of work, never inside a request.
 */
final readonly class PackageBootstrap implements PackageBootstrapInterface
{
    private const string MYSQL_LINK = 'Kinetis\\Persistence\\Contract\\MysqlLink';

    private const string POSTGRES_LINK = 'Kinetis\\Persistence\\Contract\\PostgresLink';

    private const string SQL_LINK = 'Kinetis\\Persistence\\Contract\\SqlLink';

    #[\Override]
    public function register(AppScope $app, Config $config): void
    {
        $driver = $config->string('SESSION_DRIVER', '');

        if ($driver === '') {
            return;
        }

        if ($driver === 'sql') {
            $connection = $config->string('SESSION_DB_CONNECTION', 'default');
            $app->bind(
                SessionStoreInterface::class,
                static fn (ContainerInterface $container): SqlSessionStore => self::sqlStore($container, $connection),
                eager: true,
            );

            return;
        }

        $factory = match ($driver) {
            'file' => static fn (): FileSessionStore => new FileSessionStore(
                $config->string('SESSION_FILES_DIR', \sys_get_temp_dir() . '/kinetis-sessions'),
            ),
            'redis' => self::redisFactory(...),
            default => throw new SessionException(
                "Unknown SESSION_DRIVER \"{$driver}\"; valid values: file, redis, sql.",
            ),
        };

        $app->bind(SessionStoreInterface::class, $factory);
    }

    /**
     * Takes the application's own cache binding (AppScope::boot()
     * resolves RedisSimpleCache when Redis is configured, and a consumer
     * that bound its own wins) and requires it to be the concrete
     * optional class, since update() needs its conditional replace().
     */
    private static function redisFactory(ContainerInterface $container): RedisSessionStore
    {
        if (!\class_exists(RedisSimpleCache::class)) {
            throw new SessionException(
                'SESSION_DRIVER=redis needs kinetis/cache-redis: composer require kinetis/cache-redis.',
            );
        }

        $cache = $container->get(CacheInterface::class);

        if (!$cache instanceof RedisSimpleCache) {
            throw new SessionException(
                'SESSION_DRIVER=redis found no Redis cache binding; configure Redis (REDIS_URL, REDIS_HOST, '
                . 'or REDIS_CLUSTER with REDIS_CLUSTER_SEEDS) so AppScope::boot() binds RedisSimpleCache, or '
                . 'bind one in bootstrap.php.',
            );
        }

        return new RedisSessionStore($cache);
    }

    /**
     * The `db.{$connection}` binding when one exists, which is how
     * kinetis/database-bridge binds every configured connection. Without
     * it, the default connection falls back to a MysqlLink, then a
     * PostgresLink, the application bound itself.
     */
    private static function sqlStore(ContainerInterface $container, string $connection): SqlSessionStore
    {
        if (!\interface_exists(self::SQL_LINK)) {
            throw new SessionException(
                'SESSION_DRIVER=sql needs kinetis/persistence: composer require kinetis/persistence.',
            );
        }

        $id = "db.{$connection}";

        if ($container->has($id)) {
            $link = $container->get($id);

            if (!$link instanceof \Kinetis\Persistence\Contract\SqlLink) {
                throw new SessionException(
                    "SESSION_DB_CONNECTION is \"{$connection}\", and \"{$id}\" is bound to "
                    . \get_debug_type($link) . ', which is not a ' . self::SQL_LINK . '.',
                );
            }

            return new SqlSessionStore($link);
        }

        if ($connection !== 'default') {
            $key = 'DB_' . \strtoupper($connection) . '_CONNECTION';

            throw new SessionException(
                "SESSION_DB_CONNECTION is \"{$connection}\", and nothing is bound as \"{$id}\"; set {$key} "
                . "so kinetis/database-bridge binds it, or bind \"{$id}\" in bootstrap.php.",
            );
        }

        foreach ([self::MYSQL_LINK, self::POSTGRES_LINK] as $contract) {
            if ($container->has($contract)) {
                /** @var \Kinetis\Persistence\Contract\SqlLink $link */
                $link = $container->get($contract);

                return new SqlSessionStore($link);
            }
        }

        throw new SessionException(
            'SESSION_DRIVER=sql found no database binding; install kinetis/database-bridge and set '
            . 'DB_CONNECTION, or SESSION_DB_CONNECTION with its DB_<NAME>_CONNECTION, so it binds a '
            . 'connection, or bind a link in bootstrap.php.',
        );
    }
}
