<?php

declare(strict_types=1);

namespace Kinetis\Session\Tests;

use Kinetis\Config\Config;
use Kinetis\Container\AppScope;
use Kinetis\Session\Exception\SessionException;
use Kinetis\Session\PackageBootstrap;
use Kinetis\Session\SessionStoreInterface;
use Kinetis\Session\Store\FileSessionStore;
use Kinetis\Session\Store\RedisSessionStore;
use Kinetis\Session\Store\SqlSessionStore;
use Kinetis\SimpleCache\NullSimpleCache;
use PHPUnit\Framework\TestCase;
use Psr\SimpleCache\CacheInterface;

final class PackageBootstrapTest extends TestCase
{
    public function test_no_driver_configured_binds_nothing(): void
    {
        $app = new AppScope();
        new PackageBootstrap()->register($app, new Config([]));

        self::assertFalse($app->has(SessionStoreInterface::class));
    }

    public function test_file_driver_binds_a_file_store(): void
    {
        $app = new AppScope();
        $directory = \sys_get_temp_dir() . '/kinetis-bootstrap-test-' . \bin2hex(\random_bytes(6));
        new PackageBootstrap()->register($app, new Config([
            'SESSION_DRIVER' => 'file',
            'SESSION_FILES_DIR' => $directory,
        ]));
        $app->boot();

        self::assertInstanceOf(FileSessionStore::class, $app->get(SessionStoreInterface::class));
        @\rmdir($directory);
    }

    /**
     * The store takes whatever cache AppScope::boot() bound. Building
     * that client opens no connection, so no server is needed here.
     */
    public function test_redis_driver_uses_the_bound_redis_cache(): void
    {
        $config = new Config(['SESSION_DRIVER' => 'redis', 'REDIS_HOST' => 'localhost']);
        $app = new AppScope();
        $app->instance(Config::class, $config);
        new PackageBootstrap()->register($app, $config);
        $app->boot();

        self::assertInstanceOf(RedisSessionStore::class, $app->get(SessionStoreInterface::class));
    }

    /**
     * The binding decides, not the configuration: Redis is configured
     * here, so a factory building its own client would have succeeded.
     * Reading the bound cache instead is what keeps one client per
     * application, and the refusal names every way to configure Redis.
     */
    public function test_redis_driver_refuses_a_cache_binding_that_is_not_redis(): void
    {
        $config = new Config(['SESSION_DRIVER' => 'redis', 'REDIS_HOST' => 'localhost']);
        $app = new AppScope();
        $app->instance(Config::class, $config);
        $app->instance(CacheInterface::class, new NullSimpleCache());
        new PackageBootstrap()->register($app, $config);
        $app->boot();

        $this->expectException(SessionException::class);
        $this->expectExceptionMessage('REDIS_CLUSTER_SEEDS');

        $app->get(SessionStoreInterface::class);
    }

    public function test_sql_driver_resolves_whatever_link_is_bound(): void
    {
        $app = new AppScope();
        $app->instance(
            'Kinetis\\Persistence\\Contract\\MysqlLink',
            new Fixtures\FakeSessionLink(),
        );
        new PackageBootstrap()->register($app, new Config(['SESSION_DRIVER' => 'sql']));
        $app->boot();

        self::assertInstanceOf(SqlSessionStore::class, $app->get(SessionStoreInterface::class));
    }

    public function test_sql_driver_with_no_link_bound_fails_boot_naming_the_fix(): void
    {
        $app = new AppScope();
        new PackageBootstrap()->register($app, new Config(['SESSION_DRIVER' => 'sql']));

        $this->expectException(SessionException::class);
        $this->expectExceptionMessage(
            'install kinetis/database-bridge and set DB_CONNECTION, or SESSION_DB_CONNECTION',
        );

        $app->boot();
    }

    public function test_sql_driver_uses_the_named_connection_binding(): void
    {
        $named = new Fixtures\FakeSessionLink();
        $default = new Fixtures\FakeSessionLink();
        $app = new AppScope();
        $app->instance('db.sessions', $named);
        $app->instance('db.default', $default);
        new PackageBootstrap()->register($app, new Config([
            'SESSION_DRIVER' => 'sql',
            'SESSION_DB_CONNECTION' => 'sessions',
        ]));
        $app->boot();

        self::assertNull(self::store($app)->read('session-id'));
        self::assertCount(1, $named->statements);
        self::assertSame([], $default->statements);
    }

    /**
     * DB_CONNECTION=pgsql binds "db.default" (and PostgresLink); the
     * application also binds a MysqlLink of its own. The session belongs
     * on the default connection, not on whichever contract is bound.
     */
    public function test_sql_driver_prefers_db_default_over_a_separately_bound_mysql_link(): void
    {
        $default = new Fixtures\FakeSessionLink();
        $mysql = new Fixtures\FakeSessionLink();
        $app = new AppScope();
        $app->instance('db.default', $default);
        $app->instance('Kinetis\\Persistence\\Contract\\MysqlLink', $mysql);
        new PackageBootstrap()->register($app, new Config([
            'SESSION_DRIVER' => 'sql',
            'DB_CONNECTION' => 'pgsql',
        ]));
        $app->boot();

        self::store($app)->read('session-id');

        self::assertCount(1, $default->statements);
        self::assertSame([], $mysql->statements);
    }

    public function test_sql_driver_with_a_missing_named_connection_names_its_key(): void
    {
        $app = new AppScope();
        $app->instance('Kinetis\\Persistence\\Contract\\MysqlLink', new Fixtures\FakeSessionLink());
        new PackageBootstrap()->register($app, new Config([
            'SESSION_DRIVER' => 'sql',
            'SESSION_DB_CONNECTION' => 'sessions',
        ]));

        $this->expectException(SessionException::class);
        $this->expectExceptionMessage(
            'SESSION_DB_CONNECTION is "sessions", and nothing is bound as "db.sessions"; set DB_SESSIONS_CONNECTION',
        );

        $app->boot();
    }

    public function test_sql_driver_refuses_a_connection_binding_that_is_not_a_sql_link(): void
    {
        $app = new AppScope();
        $app->instance('db.default', new \stdClass());
        new PackageBootstrap()->register($app, new Config(['SESSION_DRIVER' => 'sql']));

        $this->expectException(SessionException::class);
        $this->expectExceptionMessage(
            'SESSION_DB_CONNECTION is "default", and "db.default" is bound to stdClass, which is not a '
            . 'Kinetis\\Persistence\\Contract\\SqlLink.',
        );

        $app->boot();
    }

    public function test_sql_driver_resolves_its_link_at_boot(): void
    {
        $resolved = 0;
        $app = new AppScope();
        $app->bind('db.default', static function () use (&$resolved): Fixtures\FakeSessionLink {
            $resolved++;

            return new Fixtures\FakeSessionLink();
        });
        new PackageBootstrap()->register($app, new Config(['SESSION_DRIVER' => 'sql']));

        self::assertSame(0, $resolved);

        $app->boot();

        self::assertSame(1, $resolved);
    }

    public function test_an_unknown_driver_throws_naming_the_valid_set(): void
    {
        $this->expectException(SessionException::class);
        $this->expectExceptionMessage('file, redis, sql');

        new PackageBootstrap()->register(new AppScope(), new Config(['SESSION_DRIVER' => 'memcached']));
    }

    private static function store(AppScope $app): SqlSessionStore
    {
        $store = $app->get(SessionStoreInterface::class);
        self::assertInstanceOf(SqlSessionStore::class, $store);

        return $store;
    }
}
