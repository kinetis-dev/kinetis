<?php

declare(strict_types=1);

namespace Kinetis\DatabaseBridge\Tests;

use Kinetis\Cache\RoutesFile;
use Kinetis\Config\Config;
use Kinetis\Container\AppScope;
use Kinetis\Container\RequestScope;
use Kinetis\DatabaseBridge\PackageBootstrap;
use Kinetis\DatabaseBridge\Tests\Fixtures\FakeSqlLink;
use Kinetis\DatabaseBridge\Tests\Fixtures\RowsMysqlLink;
use Kinetis\Persistence\Contract\MysqlLink;
use Kinetis\Persistence\Contract\PostgresLink;
use Kinetis\Persistence\Contract\SqlLink;
use Kinetis\Persistence\Driver\PdoMysqlClient;
use Kinetis\Persistence\Driver\PdoPgsqlClient;
use Kinetis\Persistence\TransactionGuard;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use ReflectionProperty;

final class PackageBootstrapTest extends TestCase
{
    public function test_without_db_connection_no_connection_is_bound(): void
    {
        $app = self::bootedApp([]);

        self::assertFalse($app->has(MysqlLink::class));
        self::assertFalse($app->has(PostgresLink::class));
        self::assertFalse($app->has(SqlLink::class));
    }

    public function test_the_default_connection_is_bound_under_its_dialect_contract_and_sql_link(): void
    {
        $mysql = self::bootedApp(['DB_CONNECTION' => 'mysql', 'DB_PASSWORD' => 'secret']);
        $postgres = self::bootedApp(['DB_CONNECTION' => 'pgsql', 'DB_PASSWORD' => 'secret']);

        self::assertInstanceOf(PdoMysqlClient::class, $mysql->get(MysqlLink::class));
        self::assertSame($mysql->get(MysqlLink::class), $mysql->get(SqlLink::class));
        self::assertFalse($mysql->has(PostgresLink::class));
        self::assertInstanceOf(PdoPgsqlClient::class, $postgres->get(PostgresLink::class));
        self::assertSame($postgres->get(PostgresLink::class), $postgres->get(SqlLink::class));
        self::assertFalse($postgres->has(MysqlLink::class));
    }

    public function test_resolving_sql_link_registers_no_second_close(): void
    {
        $app = self::bootedApp(['DB_CONNECTION' => 'mysql', 'DB_PASSWORD' => 'secret']);
        /** @var PdoMysqlClient $link */
        $link = $app->get(SqlLink::class);

        self::assertCount(1, self::disposeCallbacks($app));

        $app->dispose();

        self::assertTrue($link->isClosed());
    }

    public function test_disposing_the_application_closes_the_connection_it_built(): void
    {
        $app = self::bootedApp(['DB_CONNECTION' => 'mysql', 'DB_PASSWORD' => 'secret']);
        /** @var PdoMysqlClient $link */
        $link = $app->get(MysqlLink::class);

        self::assertFalse($link->isClosed());

        $app->dispose();

        self::assertTrue($link->isClosed());
    }

    public function test_the_default_connection_opens_at_boot(): void
    {
        $app = new AppScope();
        $app->instance(LoggerInterface::class, new NullLogger());
        new PackageBootstrap()->register($app, new Config(['DB_CONNECTION' => 'mysql', 'DB_PASSWORD' => 'secret']));

        self::assertSame([], self::disposeCallbacks($app), 'nothing is built while bootstraps register');

        $app->boot();

        self::assertCount(1, self::disposeCallbacks($app), 'boot() built the default link');
        self::assertSame($app->get('db.default'), $app->get(MysqlLink::class));
    }

    /**
     * The application's bootstrap.php runs after this package's, so a
     * replaced "db.default" means the package's factory never runs and
     * no pool of its own is ever opened.
     */
    public function test_a_replaced_default_connection_is_never_built(): void
    {
        $own = new RowsMysqlLink();
        $app = self::bootedApp(
            ['DB_CONNECTION' => 'mysql', 'DB_PASSWORD' => 'secret'],
            static fn (AppScope $app) => $app->instance('db.default', $own),
        );

        self::assertSame([], self::disposeCallbacks($app), 'the bridge built no link');
        self::assertSame($own, $app->get(MysqlLink::class));
        self::assertSame($own, $app->get(SqlLink::class));

        $app->dispose();

        self::assertSame(0, $own->closeCalls, "the replacement is the application's to close");
    }

    public function test_a_default_connection_replaced_in_the_project_bootstrap_is_never_built(): void
    {
        $app = new AppScope();
        $app->instance(LoggerInterface::class, new NullLogger());
        RoutesFile::loadBootstrap(__DIR__ . '/Fixtures/ReplacedDefaultProject', [PackageBootstrap::class])(
            $app,
            new Config(['DB_CONNECTION' => 'mysql', 'DB_PASSWORD' => 'secret']),
        );
        $app->boot();

        self::assertSame([], self::disposeCallbacks($app), 'the bridge built no link');
        self::assertInstanceOf(RowsMysqlLink::class, $app->get(SqlLink::class));
    }

    public function test_a_lazy_replacement_of_the_default_connection_is_what_the_aliases_return(): void
    {
        $own = new RowsMysqlLink();
        $built = 0;
        $app = self::bootedApp(
            ['DB_CONNECTION' => 'mysql', 'DB_PASSWORD' => 'secret'],
            static function (AppScope $app) use ($own, &$built): void {
                $app->bind('db.default', static function () use ($own, &$built): MysqlLink {
                    $built++;

                    return $own;
                });
            },
        );

        self::assertSame(0, $built, 'the replacement carries no eager mark of its own');
        self::assertSame($own, $app->get(SqlLink::class));
        self::assertSame($own, $app->get(MysqlLink::class));
        self::assertSame(1, $built);
        self::assertSame([], self::disposeCallbacks($app));
    }

    public function test_binding_a_contract_type_replaces_only_that_alias(): void
    {
        $own = new RowsMysqlLink();
        $app = self::bootedApp(
            ['DB_CONNECTION' => 'mysql', 'DB_PASSWORD' => 'secret'],
            static fn (AppScope $app) => $app->instance(MysqlLink::class, $own),
        );

        self::assertSame($own, $app->get(MysqlLink::class));
        self::assertInstanceOf(PdoMysqlClient::class, $app->get(SqlLink::class));
        self::assertSame($app->get('db.default'), $app->get(SqlLink::class));
    }

    public function test_a_default_link_of_another_dialect_is_refused_naming_both(): void
    {
        $app = self::bootedApp(
            ['DB_CONNECTION' => 'mysql', 'DB_PASSWORD' => 'secret'],
            fn (AppScope $app) => $app->instance('db.default', $this->createStub(PostgresLink::class)),
        );

        foreach ([MysqlLink::class, SqlLink::class] as $id) {
            try {
                $app->get($id);
                self::fail("{$id} resolved a PostgreSQL link under DB_CONNECTION=mysql.");
            } catch (LogicException $e) {
                self::assertStringStartsWith(
                    'DB_CONNECTION is "mysql", which needs a ' . MysqlLink::class . ', and "db.default" is bound to a PostgreSQL link (',
                    $e->getMessage(),
                );
            }
        }
    }

    public function test_an_unknown_or_empty_dialect_is_refused_while_registering(): void
    {
        foreach (['', 'sqlite'] as $dialect) {
            try {
                self::bootedApp(['DB_CONNECTION' => $dialect, 'DB_PASSWORD' => 'secret']);
                self::fail("DB_CONNECTION=\"{$dialect}\" was accepted.");
            } catch (InvalidArgumentException $e) {
                self::assertSame('DB_CONNECTION must be "mysql" or "pgsql".', $e->getMessage());
            }
        }
    }

    public function test_a_connection_named_app_is_refused(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('DB_APP_CONNECTION names a connection "app"');

        self::bootedApp(['DB_APP_CONNECTION' => 'mysql']);
    }

    public function test_without_db_connection_nothing_is_registered_to_close(): void
    {
        $app = self::bootedApp([]);

        self::assertSame([], self::disposeCallbacks($app));
    }

    public function test_disposing_twice_closes_the_connection_once(): void
    {
        $app = self::bootedApp(['DB_CONNECTION' => 'pgsql', 'DB_PASSWORD' => 'secret']);
        /** @var PdoPgsqlClient $link */
        $link = $app->get(PostgresLink::class);

        self::assertCount(1, self::disposeCallbacks($app), 'one close for the one connection built');

        $app->dispose();
        $app->dispose();

        self::assertTrue($link->isClosed());
        self::assertSame([], self::disposeCallbacks($app), 'the second disposal has nothing left to run');
    }

    /**
     * A connection no entity names (a queue's own block, one the
     * application queries directly) is bound but opens on first use.
     */
    public function test_a_named_connection_is_bound_and_opens_on_first_resolution(): void
    {
        $app = self::bootedApp(['DB_REPORTS_CONNECTION' => 'pgsql', 'DB_REPORTS_PASSWORD' => 'secret']);

        self::assertFalse($app->has(MysqlLink::class));
        self::assertFalse($app->has(PostgresLink::class));
        self::assertFalse($app->has(SqlLink::class));
        self::assertTrue($app->has('db.reports'));
        self::assertSame([], self::disposeCallbacks($app), 'not built at boot');

        /** @var PdoPgsqlClient $link */
        $link = $app->get('db.reports');

        self::assertSame($link, $app->get('db.reports'));
        self::assertCount(1, self::disposeCallbacks($app));

        $app->dispose();

        self::assertTrue($link->isClosed());
    }

    public function test_an_application_sql_link_binding_wins_over_the_alias(): void
    {
        $own = new FakeSqlLink();
        $app = self::bootedApp(
            ['DB_CONNECTION' => 'mysql', 'DB_PASSWORD' => 'secret'],
            static fn (AppScope $app) => $app->instance(SqlLink::class, $own),
        );

        self::assertSame($own, $app->get(SqlLink::class));
        self::assertInstanceOf(PdoMysqlClient::class, $app->get(MysqlLink::class));
    }

    /**
     * The guard's own construction is what resolves the logger, so a
     * logger never resolved is a guard never built.
     */
    public function test_a_scope_that_never_resolves_the_guard_constructs_none_and_registers_no_cleanup(): void
    {
        $resolutions = 0;
        $app = new AppScope();
        $app->bind(LoggerInterface::class, static function () use (&$resolutions): LoggerInterface {
            $resolutions++;

            return new NullLogger();
        }, shared: false);
        new PackageBootstrap()->register($app, new Config([]));
        $app->boot();

        $scope = $app->createRequestScope();

        self::assertSame([], self::disposeCallbacks($scope));
        $scope->dispose();
        self::assertSame(0, $resolutions);
    }

    public function test_resolving_the_guard_registers_exactly_one_cleanup_on_that_scope(): void
    {
        $app = self::bootedApp([]);
        $scope = $app->createRequestScope();

        $guard = $scope->get(TransactionGuard::class);

        self::assertSame($guard, $scope->get(TransactionGuard::class));
        self::assertCount(1, self::disposeCallbacks($scope));
    }

    public function test_each_unit_of_work_cleans_up_its_own_guard_only(): void
    {
        $app = self::bootedApp([]);
        $first = $app->createRequestScope();
        $second = $app->createRequestScope();
        $link = new FakeSqlLink();

        $first->get(TransactionGuard::class)->beginTransaction($link);
        self::assertNotSame($first->get(TransactionGuard::class), $second->get(TransactionGuard::class));

        $second->dispose();
        self::assertFalse($link->transactions[0]->rolledBack, 'another unit of work ending leaves this transaction alone');

        $first->dispose();
        self::assertTrue($link->transactions[0]->rolledBack);
    }

    /**
     * Boots the way the framework does: this package's bootstrap, then
     * $bootstrap, the application's bootstrap.php, then boot().
     *
     * @param array<string, string> $values
     * @param (\Closure(AppScope): mixed)|null $bootstrap
     */
    private static function bootedApp(array $values, ?\Closure $bootstrap = null): AppScope
    {
        $app = new AppScope();
        $app->instance(LoggerInterface::class, new NullLogger());
        new PackageBootstrap()->register($app, new Config($values));

        if ($bootstrap !== null) {
            $bootstrap($app);
        }

        $app->boot();

        return $app;
    }

    /** @return list<callable(): void> */
    private static function disposeCallbacks(AppScope|RequestScope $scope): array
    {
        /** @var list<callable(): void> */
        return new ReflectionProperty($scope::class, 'disposeCallbacks')->getValue($scope);
    }
}
