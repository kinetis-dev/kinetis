<?php

declare(strict_types=1);

namespace Kinetis\DatabaseBridge\Tests;

use Kinetis\Config\Config;
use Kinetis\Container\AppScope;
use Kinetis\Container\RequestScope;
use Kinetis\DatabaseBridge\OrmMetadata;
use Kinetis\DatabaseBridge\PackageBootstrap;
use Kinetis\DatabaseBridge\PostgresReadReplicaLink;
use Kinetis\DatabaseBridge\Tests\Fixtures\NamedOrm\Report;
use Kinetis\DatabaseBridge\Tests\Fixtures\Replicas\Marker;
use Kinetis\Http\Readiness\ReadinessChecks;
use Kinetis\Http\RequestMethod;
use Kinetis\Orm\OrmFactory;
use Kinetis\Orm\OrmFactoryRegistry;
use Kinetis\Orm\Metadata\MetadataRegistry;
use Kinetis\Persistence\Exception\ConnectionException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Which OrmFactory each scope resolves for a connection with read
 * replicas: on a safe HTTP request one over the request's read-replica
 * link, so transaction() pins the request to the primary; everywhere else
 * the application scope's. The PDO PostgreSQL client reads no server for
 * its JSON depth and connects on first use, and its primary refuses the
 * connect, so a session fails at its begin, after the link pinned.
 */
final class ReadReplicaOrmTest extends TestCase
{
    private const array PGSQL = [
        'DB_CONNECTION' => 'pgsql',
        'DB_HOST' => '127.0.0.1',
        'DB_PORT' => '1',
        'DB_PASSWORD' => 'secret',
        'DB_DRIVER' => 'pdo',
        'DB_CONNECT_TIMEOUT' => '1',
        'DB_READ_HOSTS' => 'replica-1.internal, replica-2.internal',
    ];

    private const array REPORTING = [
        'DB_REPORTING_CONNECTION' => 'pgsql',
        'DB_REPORTING_HOST' => '127.0.0.1',
        'DB_REPORTING_PORT' => '1',
        'DB_REPORTING_PASSWORD' => 'secret',
        'DB_REPORTING_DRIVER' => 'pdo',
        'DB_REPORTING_CONNECT_TIMEOUT' => '1',
        'DB_REPORTING_READ_HOSTS' => 'reporting-replica.internal',
    ];

    /**
     * @param array<string, string> $config
     * @param list<class-string> $entities
     */
    private static function app(array $config, array $entities = [Marker::class]): AppScope
    {
        $app = new AppScope();
        $app->instance(LoggerInterface::class, new NullLogger());
        $app->instance(ReadinessChecks::class, new ReadinessChecks());
        $app->instance(OrmMetadata::class, OrmMetadata::fromArray(MetadataRegistry::fromClasses($entities)->toArray()));
        new PackageBootstrap()->register($app, new Config($config));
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

    private static function beginFails(OrmFactory $factory): void
    {
        try {
            $factory->transaction(static fn (): null => null);
            self::fail('The session began on a primary that refuses connections.');
        } catch (ConnectionException) {
        }
    }

    public function test_a_safe_requests_orm_transaction_pins_the_request_to_the_primary(): void
    {
        $app = self::app(self::PGSQL);
        $scope = self::request($app, 'GET');

        /** @var OrmFactory $factory */
        $factory = $scope->get(OrmFactory::class);
        self::beginFails($factory);

        $link = $scope->get('db.default');
        self::assertInstanceOf(PostgresReadReplicaLink::class, $link);
        self::assertSame($app->get('db.default'), $link->reader(), 'a read after the transaction reaches a replica');
    }

    public function test_a_safe_request_resolves_its_own_factory_over_its_link(): void
    {
        $app = self::app(self::PGSQL);
        $scope = self::request($app, 'GET');
        /** @var OrmFactory $appFactory */
        $appFactory = $app->get(OrmFactory::class);

        /** @var OrmFactory $factory */
        $factory = $scope->get(OrmFactory::class);
        /** @var OrmFactoryRegistry $factories */
        $factories = $scope->get(OrmFactoryRegistry::class);

        self::assertNotSame($appFactory, $factory);
        self::assertSame($factory, $scope->get(OrmFactory::class));
        self::assertSame($factory, $factories->factory('default'));
        self::assertSame($factory, $factories->factoryFor(Marker::class));
        self::assertSame($appFactory->jsonDepth(), $factory->jsonDepth());
        self::assertNotSame($factory, self::request($app, 'GET')->get(OrmFactory::class), 'each request has its own');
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

    #[DataProvider('primaryScopes')]
    public function test_every_other_scope_resolves_the_application_scopes_factory(?string $method): void
    {
        $app = self::app(self::PGSQL);
        $scope = self::request($app, $method);

        self::assertSame($app->get(OrmFactory::class), $scope->get(OrmFactory::class));
        self::assertSame($app->get(OrmFactoryRegistry::class), $scope->get(OrmFactoryRegistry::class));
    }

    public function test_without_read_hosts_a_safe_request_resolves_the_application_scopes_factory(): void
    {
        $app = self::app(['DB_READ_HOSTS' => ''] + self::PGSQL);
        $scope = self::request($app, 'GET');

        self::assertSame($app->get(OrmFactory::class), $scope->get(OrmFactory::class));
        self::assertSame($app->get(OrmFactoryRegistry::class), $scope->get(OrmFactoryRegistry::class));
    }

    /**
     * Each connection follows its own keys: replicas on "reporting" alone
     * derive that connection's factory and leave the default one alone.
     */
    public function test_a_named_connections_orm_transaction_pins_that_connection_alone(): void
    {
        $app = self::app(['DB_READ_HOSTS' => ''] + self::REPORTING + self::PGSQL, [Marker::class, Report::class]);
        $scope = self::request($app, 'GET');
        /** @var OrmFactoryRegistry $appFactories */
        $appFactories = $app->get(OrmFactoryRegistry::class);

        /** @var OrmFactoryRegistry $factories */
        $factories = $scope->get(OrmFactoryRegistry::class);

        self::assertSame($appFactories->factory('default'), $factories->factory('default'));
        self::assertSame($appFactories->factory('default'), $scope->get(OrmFactory::class));
        self::assertNotSame($appFactories->factory('reporting'), $factories->factory('reporting'));

        self::beginFails($factories->factoryFor(Report::class));

        $link = $scope->get('db.reporting');
        self::assertInstanceOf(PostgresReadReplicaLink::class, $link);
        self::assertSame($app->get('db.reporting'), $link->reader(), 'a read after the transaction reaches a replica');
    }
}
