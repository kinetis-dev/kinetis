<?php

declare(strict_types=1);

namespace Kinetis\DatabaseBridge\Tests;

use Closure;
use Kinetis\Config\Config;
use Kinetis\Container\AppScope;
use Kinetis\DatabaseBridge\OrmMetadata;
use Kinetis\DatabaseBridge\PackageBootstrap;
use Kinetis\DatabaseBridge\Tests\Fixtures\NamedOrm\Report;
use Kinetis\DatabaseBridge\Tests\Fixtures\OrmProject\Entities\Post;
use Kinetis\DatabaseBridge\Tests\Fixtures\RowsMysqlLink;
use Kinetis\Http\Readiness\ReadinessChecks;
use Kinetis\Orm\Metadata\MetadataRegistry;
use Kinetis\Persistence\Contract\MysqlLink;
use Kinetis\Persistence\Exception\ConnectionException;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Every eager connection gets one readiness check, named by its binding
 * id and running `SELECT 1` on the root link bound under it; a lazy
 * connection gets none and is never opened by a probe.
 */
final class SqlLinkReadinessCheckTest extends TestCase
{
    private const array CONFIG = [
        'DB_CONNECTION' => 'mysql',
        'DB_PASSWORD' => 'secret',
        'DB_REPORTING_CONNECTION' => 'pgsql',
        'DB_REPORTING_PASSWORD' => 'secret',
        'DB_AUDIT_CONNECTION' => 'mysql',
        'DB_AUDIT_PASSWORD' => 'secret',
    ];

    private ReadinessChecks $checks;

    #[\Override]
    protected function setUp(): void
    {
        $this->checks = new ReadinessChecks();
    }

    /**
     * The bridge registers with the default and the entity-named
     * "reporting" connection eager and "audit" lazy; $bootstrap stands in
     * for the application's bootstrap.php.
     *
     * @param Closure(AppScope): void $bootstrap
     */
    private function app(Closure $bootstrap): AppScope
    {
        $app = new AppScope();
        $app->instance(LoggerInterface::class, new NullLogger());
        $app->instance(ReadinessChecks::class, $this->checks);
        $app->instance(OrmMetadata::class, OrmMetadata::fromArray(MetadataRegistry::fromClasses([Post::class, Report::class])->toArray()));
        new PackageBootstrap()->register($app, new Config(self::CONFIG));
        $bootstrap($app);
        $app->boot();

        return $app;
    }

    public function test_each_eager_connection_is_checked_with_select_1_and_the_lazy_one_is_never_opened(): void
    {
        $default = new RowsMysqlLink();
        $reporting = new RowsMysqlLink();
        $auditBuilds = 0;

        $this->app(static function (AppScope $app) use ($default, $reporting, &$auditBuilds): void {
            $app->instance('db.default', $default);
            $app->instance('db.reporting', $reporting);
            $app->bind('db.audit', static function () use (&$auditBuilds): MysqlLink {
                $auditBuilds++;

                throw new RuntimeException('the lazy connection was opened');
            });
        });

        self::assertSame([], $this->checks->probe(new NullLogger()));
        self::assertSame(['SELECT 1'], $default->statements);
        self::assertSame(['SELECT 1'], $reporting->statements);
        self::assertSame(0, $auditBuilds);
    }

    public function test_a_failing_link_is_reported_under_its_binding_id(): void
    {
        $this->app(static function (AppScope $app): void {
            $app->instance('db.default', new RowsMysqlLink());
            $app->bind('db.reporting', static function (): MysqlLink {
                throw new ConnectionException('Connection refused');
            });
        });

        self::assertSame(['db.reporting'], $this->checks->probe(new NullLogger()));
    }

    public function test_a_binding_that_is_not_a_sql_link_fails_its_check(): void
    {
        $this->app(static function (AppScope $app): void {
            $app->instance('db.default', new \stdClass());
            $app->instance('db.reporting', new RowsMysqlLink());
        });

        self::assertSame(['db.default'], $this->checks->probe(new NullLogger()));
    }
}
