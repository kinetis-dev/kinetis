<?php

declare(strict_types=1);

namespace Kinetis\DatabaseBridge\Tests;

use Closure;
use InvalidArgumentException;
use Kinetis\Config\Config;
use Kinetis\Container\AppScope;
use Kinetis\Container\RequestScope;
use Kinetis\DatabaseBridge\MysqlReadReplicaLink;
use Kinetis\DatabaseBridge\PackageBootstrap;
use Kinetis\DatabaseBridge\PostgresReadReplicaLink;
use Kinetis\DatabaseBridge\Tests\Fixtures\FakeSqlLink;
use Kinetis\DatabaseBridge\Tests\Fixtures\RowsMysqlLink;
use Kinetis\Http\Readiness\ReadinessChecks;
use Kinetis\Http\RequestMethod;
use Kinetis\Persistence\Contract\MysqlLink;
use Kinetis\Persistence\Contract\PostgresLink;
use Kinetis\Persistence\Contract\SqlLink;
use Kinetis\Persistence\Driver\PdoMysqlClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use ReflectionProperty;

/**
 * Which link each scope resolves for a connection with read replicas: a
 * read-replica link only on a safe HTTP request, the application scope's
 * link itself everywhere else. The PDO driver connects on first use, so
 * nothing here reaches a server.
 */
final class ReadReplicaBindingTest extends TestCase
{
    private const array MYSQL = [
        'DB_CONNECTION' => 'mysql',
        'DB_HOST' => 'primary.internal',
        'DB_PASSWORD' => 'secret',
        'DB_DRIVER' => 'pdo',
        'DB_READ_HOSTS' => 'replica-1.internal, replica-2.internal',
    ];

    private ReadinessChecks $readiness;

    #[\Override]
    protected function setUp(): void
    {
        $this->readiness = new ReadinessChecks();
    }

    /**
     * @param array<string, string> $config
     * @param (Closure(AppScope): void)|null $bootstrap
     */
    private function app(array $config, ?Closure $bootstrap = null): AppScope
    {
        $app = new AppScope();
        $app->instance(LoggerInterface::class, new NullLogger());
        $app->instance(ReadinessChecks::class, $this->readiness);
        new PackageBootstrap()->register($app, new Config($config));

        if ($bootstrap !== null) {
            $bootstrap($app);
        }

        $app->boot();

        return $app;
    }

    private static function request(AppScope $app, ?string $method): RequestScope
    {
        $scope = $app->createRequestScope();

        if ($method !== null) {
            $scope->instance(RequestMethod::class, new RequestMethod($method));
        }

        return $scope;
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function safeMethods(): iterable
    {
        foreach (['GET', 'HEAD', 'OPTIONS', 'QUERY'] as $method) {
            yield $method => [$method];
        }
    }

    #[DataProvider('safeMethods')]
    public function test_a_safe_request_resolves_one_read_replica_link_under_every_id(string $method): void
    {
        $app = $this->app(self::MYSQL);
        $scope = self::request($app, $method);

        $link = $scope->get('db.default');

        self::assertInstanceOf(MysqlReadReplicaLink::class, $link);
        self::assertSame($link, $scope->get('db.default'));
        self::assertSame($link, $scope->get(MysqlLink::class));
        self::assertSame($link, $scope->get(SqlLink::class));
        self::assertNotSame($link, self::request($app, $method)->get('db.default'), 'each request has its own');
        self::assertInstanceOf(PdoMysqlClient::class, $link->reader());
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function primaryScopes(): iterable
    {
        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            yield $method => [$method];
        }

        yield 'a job, a command or an MCP message' => [null];
    }

    /**
     * Not a link over the application scope's link, but that object.
     */
    #[DataProvider('primaryScopes')]
    public function test_every_other_scope_resolves_the_application_scopes_link_itself(?string $method): void
    {
        $app = $this->app(self::MYSQL);
        $scope = self::request($app, $method);
        $primary = $app->get('db.default');

        self::assertInstanceOf(PdoMysqlClient::class, $primary);
        self::assertSame($primary, $scope->get('db.default'));
        self::assertSame($primary, $scope->get(MysqlLink::class));
        self::assertSame($primary, $scope->get(SqlLink::class));
    }

    public function test_the_application_scope_resolves_the_primary_link(): void
    {
        $app = $this->app(self::MYSQL);

        self::assertInstanceOf(PdoMysqlClient::class, $app->get('db.default'));
        self::assertSame($app->get('db.default'), $app->get(SqlLink::class));
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function unrouted(): iterable
    {
        yield 'unset' => [array_diff_key(self::MYSQL, ['DB_READ_HOSTS' => true])];
        yield 'empty' => [['DB_READ_HOSTS' => ''] + self::MYSQL];
    }

    /**
     * @param array<string, string> $config
     */
    #[DataProvider('unrouted')]
    public function test_without_read_hosts_a_safe_request_resolves_the_application_scopes_link(array $config): void
    {
        $app = $this->app($config);

        self::assertSame($app->get('db.default'), self::request($app, 'GET')->get('db.default'));
        self::assertSame($app->get('db.default'), self::request($app, 'GET')->get(SqlLink::class));
    }

    public function test_a_postgres_connection_gets_a_postgres_read_replica_link(): void
    {
        $app = $this->app(['DB_CONNECTION' => 'pgsql'] + self::MYSQL);

        $link = self::request($app, 'GET')->get(PostgresLink::class);

        self::assertInstanceOf(PostgresReadReplicaLink::class, $link);
        self::assertInstanceOf(PostgresLink::class, $link->reader());
    }

    public function test_a_named_connection_routes_on_its_own_keys_alone(): void
    {
        $app = $this->app([
            'DB_CONNECTION' => 'mysql',
            'DB_PASSWORD' => 'secret',
            'DB_DRIVER' => 'pdo',
            'DB_REPORTING_CONNECTION' => 'mysql',
            'DB_REPORTING_HOST' => 'reporting.internal',
            'DB_REPORTING_PASSWORD' => 'secret',
            'DB_REPORTING_DRIVER' => 'pdo',
            'DB_REPORTING_READ_HOSTS' => 'reporting-replica.internal',
        ]);
        $scope = self::request($app, 'GET');

        self::assertInstanceOf(MysqlReadReplicaLink::class, $scope->get('db.reporting'));
        self::assertSame($app->get('db.default'), $scope->get('db.default'));
        self::assertSame($app->get('db.default'), $scope->get(SqlLink::class));
    }

    /**
     * The replicas open with the link this package builds, so a
     * replacement is what every request reads.
     */
    public function test_a_replaced_connection_is_never_routed(): void
    {
        $own = new RowsMysqlLink();
        $app = $this->app(self::MYSQL, static fn (AppScope $app) => $app->instance('db.default', $own));

        self::assertSame($own, self::request($app, 'GET')->get('db.default'));
        self::assertSame($own, self::request($app, 'GET')->get(MysqlLink::class));
    }

    /**
     * A replacement neither MySQL nor Postgres is a link no replica can
     * stand in for, so a safe request reads it as it is.
     */
    public function test_a_replaced_connection_of_another_kind_is_returned_as_it_is(): void
    {
        $own = new FakeSqlLink();
        $app = $this->app(self::MYSQL, static fn (AppScope $app) => $app->instance('db.default', $own));

        self::assertSame($own, self::request($app, 'GET')->get('db.default'));
    }

    public function test_disposing_the_application_closes_every_replica_pool(): void
    {
        $app = $this->app(self::MYSQL);
        $link = self::request($app, 'GET')->get('db.default');
        self::assertInstanceOf(MysqlReadReplicaLink::class, $link);
        $replica = $link->reader();

        $app->dispose();

        self::assertTrue($replica->isClosed());
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function invalidConfigurations(): iterable
    {
        yield 'a repeated host' => [['DB_READ_HOSTS' => 'a.internal,b.internal,a.internal'] + self::MYSQL, 'DB_READ_HOSTS lists "a.internal" more than once.'];
        yield 'the primary host' => [['DB_READ_HOSTS' => 'a.internal,primary.internal'] + self::MYSQL, 'DB_READ_HOSTS lists "primary.internal", the connection\'s primary host.'];
        yield 'a blank host' => [['DB_READ_HOSTS' => 'a.internal,,b.internal'] + self::MYSQL, 'DB_READ_HOSTS lists a blank host'];
        yield 'another fallback' => [['DB_READ_FALLBACK' => 'replica'] + self::MYSQL, 'DB_READ_FALLBACK must be "primary" or "fail", got "replica".'];
        yield 'a named connection\'s repeated host' => [
            ['DB_REPORTING_CONNECTION' => 'mysql', 'DB_REPORTING_PASSWORD' => 'secret', 'DB_REPORTING_READ_HOSTS' => 'r,r'] + self::MYSQL,
            'DB_REPORTING_READ_HOSTS lists "r" more than once.',
        ];
    }

    /**
     * @param array<string, string> $config
     */
    #[DataProvider('invalidConfigurations')]
    public function test_an_invalid_replica_configuration_fails_the_boot(array $config, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $this->app($config);
    }

    /**
     * With the primary fallback a down replica fails no read, and reaching
     * it could block the probe on a mysqli connect, so it has no check.
     */
    public function test_the_primary_fallback_adds_no_readiness_check(): void
    {
        $this->app(self::MYSQL);

        self::assertSame(['db.default'], $this->checkNames());
    }

    public function test_the_fail_fallback_adds_a_readiness_check_per_replica(): void
    {
        $this->app(['DB_READ_FALLBACK' => 'fail'] + self::MYSQL);

        self::assertSame(
            ['db.default', 'db.default replica replica-1.internal', 'db.default replica replica-2.internal'],
            $this->checkNames(),
        );
    }

    /** @return list<string> */
    private function checkNames(): array
    {
        /** @var array<string, mixed> $checks */
        $checks = new ReflectionProperty(ReadinessChecks::class, 'checks')->getValue($this->readiness);

        return array_keys($checks);
    }
}
