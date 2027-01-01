<?php

declare(strict_types=1);

namespace Kinetis\DatabaseBridge;

use InvalidArgumentException;
use Kinetis\Config\Config;
use Kinetis\Container\AppScope;
use Kinetis\Container\PackageBootstrapInterface;
use Kinetis\Container\RequestScope;
use Kinetis\DatabaseBridge\Exception\DatabaseNotConfiguredException;
use Kinetis\Http\Readiness\ReadinessChecks;
use Kinetis\Http\RequestMethod;
use Kinetis\Orm\EntityManager;
use Kinetis\Orm\EntityManagerRegistry;
use Kinetis\Orm\OrmFactory;
use Kinetis\Orm\OrmFactoryRegistry;
use Kinetis\Persistence\Contract\MysqlLink;
use Kinetis\Persistence\Contract\PostgresLink;
use Kinetis\Persistence\Contract\ReportsDatabaseIdentity;
use Kinetis\Persistence\Contract\ReportsJsonDepth;
use Kinetis\Persistence\Contract\SqlLink;
use Kinetis\Persistence\TransactionGuard;
use LogicException;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Declared via extra.kinetis and run by the framework ahead of the
 * application's own bootstrap.php.
 *
 * Every RequestScope (an HTTP request, a job, an MCP message, a command)
 * resolves a lazy TransactionGuard, declared once on the application
 * scope through AppScope::bindRequestScoped(). The guard is built the
 * first time that unit of work resolves it, and its rollbackDangling() is
 * registered on that same scope's disposal then; a unit that never
 * resolves it constructs none and registers nothing.
 *
 * Every connection follows one rule. Each one configured by its
 * DB_CONNECTION or DB_{NAME}_CONNECTION key is bound as "db.{name}"
 * ("db.default" for the plain keys), a shared binding whose factory
 * builds the link and registers its close() on the application scope.
 * The application's bootstrap.php runs after this and replaces a
 * connection by binding the same id, so the replaced factory never runs
 * and the replacement stays the application's to close. "db.default" and
 * every connection the compiled entity metadata names are eager: boot()
 * opens them, after every bootstrap and before the first unit of work.
 * Any other configured connection opens on its first resolution.
 *
 * Every eager connection adds a {@see SqlLinkReadinessCheck} named by
 * its binding id, so `GET /__kinetis/ready` runs `SELECT 1` on it. A
 * lazy connection has no check, and the probe never opens one.
 *
 * A connection whose DB_READ_HOSTS (DB_{NAME}_READ_HOSTS) lists read
 * replicas gets a {@see ReadReplicas}, opened by its binding's factory
 * right after the link, and "db.{name}" is declared request-scoped too:
 * a safe HTTP request resolves a read-replica link over the application
 * scope's link, and every other scope that link itself; see
 * bindReadReplicaLink(). With DB_READ_FALLBACK=fail, an eager
 * connection adds a {@see ReadReplicaReadinessCheck} per replica; with
 * the primary fallback a down replica is no readiness failure, and
 * reaching it with `SELECT 1` could block the probe's loop on a mysqli
 * connect.
 *
 * With DB_CONNECTION set, its value names the default connection's
 * dialect, and the dialect contract (MysqlLink or PostgresLink) and
 * SqlLink are unshared aliases resolving "db.default" on every lookup,
 * from the scope the lookup is made on, so application code
 * constructor-injects either. Without it, nothing binds the contract
 * types: "no database" is a configuration, not an error.
 *
 * kinetis/orm is optional and detected with class_exists(). With it, an
 * OrmFactoryRegistry is bound for the worker and a lazy
 * EntityManagerRegistry for every RequestScope, over the "db.{name}"
 * links; see bindOrm(). OrmFactory and a request-scoped EntityManager
 * are the registries' default-connection entries. On a safe request to a
 * connection with read replicas, that connection's factory and managers
 * run on the request's read-replica link, so a transaction() pins the
 * request; see bindReadReplicaOrm(). Without kinetis/orm, no ORM service
 * is bound.
 */
final class PackageBootstrap implements PackageBootstrapInterface
{
    #[\Override]
    public function register(AppScope $app, Config $config): void
    {
        self::bindTransactionGuard($app);

        $orm = class_exists(OrmFactory::class);
        $entityConnections = [];

        if ($orm && $app->has(OrmMetadata::class)) {
            /** @var OrmMetadata $compiled */
            $compiled = $app->get(OrmMetadata::class);
            $entityConnections = $compiled->registry()->connections();
        }

        /** @var ReadinessChecks $readiness */
        $readiness = $app->get(ReadinessChecks::class);

        /** @var list<string> $routed the connections with read replicas */
        $routed = [];

        foreach ($config->scopes('DB_CONNECTION') as $connection) {
            if ($connection === 'app') {
                throw new LogicException(
                    'DB_APP_CONNECTION names a connection "app", whose DB_APP_* keys would collide with DB_APP_NAME. '
                    . 'Give that connection another name.',
                );
            }

            $id = "db.{$connection}";
            $eager = $connection === 'default' || \in_array($connection, $entityConnections, true);
            $replicas = ConnectionFactory::readReplicas($config, $connection);

            $app->bind(
                $id,
                static function (AppScope $app) use ($config, $connection, $replicas): MysqlLink|PostgresLink {
                    $link = ConnectionFactory::fromConfig($config, $connection);
                    // This package built it, so this package closes it; an
                    // application replacement of the binding never gets here.
                    $app->onDispose($link->close(...));

                    if ($replicas !== null) {
                        $app->onDispose($replicas->close(...));
                        /** @var LoggerInterface $logger */
                        $logger = $app->get(LoggerInterface::class);
                        $replicas->open($link, $logger);
                    }

                    return $link;
                },
                eager: $eager,
            );

            if ($eager) {
                $readiness->add(new SqlLinkReadinessCheck($app, $id));
            }

            if ($replicas === null) {
                continue;
            }

            self::bindReadReplicaLink($app, $id, $replicas);
            $routed[] = $connection;

            // A down replica only moves reads to the primary unless they
            // are to fail, so only then is it a readiness failure.
            if ($eager && !$replicas->fallsBack()) {
                foreach ($replicas->readinessChecks($id) as $check) {
                    $readiness->add($check);
                }
            }
        }

        $dialect = $config->get('DB_CONNECTION');

        if ($dialect !== null) {
            self::bindContracts($app, $dialect, \in_array('default', $routed, true));
        }

        if ($orm) {
            self::bindOrm($app, $routed);
        }
    }

    /**
     * Binds the dialect contract DB_CONNECTION names, and SqlLink, as
     * unshared aliases of "db.default", so each lookup returns whatever
     * that binding holds, an application replacement included. With read
     * replicas on the default connection ($routed), a request scope
     * resolves them over its own "db.default". The dialect is fixed from
     * the key, not from a built link, so nothing is opened here.
     */
    private static function bindContracts(AppScope $app, string $dialect, bool $routed): void
    {
        $contract = match ($dialect) {
            'mysql' => MysqlLink::class,
            'pgsql' => PostgresLink::class,
            default => throw new InvalidArgumentException('DB_CONNECTION must be "mysql" or "pgsql".'),
        };

        $resolve = static function (ContainerInterface $container) use ($contract, $dialect): MysqlLink|PostgresLink {
            $link = $container->get('db.default');

            if (!$link instanceof $contract) {
                throw new LogicException(
                    "DB_CONNECTION is \"{$dialect}\", which needs a {$contract}, and \"db.default\" is bound to "
                    . self::describeLink($link) . '. Set DB_CONNECTION to the dialect of the link bound as "db.default".',
                );
            }

            return $link;
        };

        $app->bind($contract, $resolve, shared: false);
        $app->bind(SqlLink::class, $resolve, shared: false);

        // A request scope resolves the same aliases over its own
        // "db.default", which is the read-replica link on a safe request.
        if ($routed) {
            $app->bindRequestScoped($contract, $resolve, shared: false);
            $app->bindRequestScoped(SqlLink::class, $resolve, shared: false);
        }
    }

    /**
     * Declares "db.{name}" request-scoped as well, for a connection with
     * read replicas: a safe HTTP request's scope builds its own
     * read-replica link over the application scope's link, once; every
     * other scope (an unsafe request, a job, a command, an MCP message)
     * resolves the application scope's link itself. So does every scope
     * whose "db.{name}" the application replaced, since the replicas open
     * only with the link this package builds.
     */
    private static function bindReadReplicaLink(AppScope $app, string $id, ReadReplicas $replicas): void
    {
        $app->bindRequestScoped($id, static function (RequestScope $scope) use ($id, $replicas): mixed {
            $link = $scope->appScope()->get($id);

            if (!$scope->isRegistered(RequestMethod::class)) {
                return $link;
            }

            /** @var RequestMethod $method */
            $method = $scope->get(RequestMethod::class);

            if (
                !$method->isSafe()
                || !($link instanceof MysqlLink || $link instanceof PostgresLink)
                || !$replicas->routes($link)
            ) {
                return $link;
            }

            // routes() holds only for the client this package built, and
            // every Kinetis\Persistence\Driver client reports both.
            /** @var (MysqlLink&ReportsDatabaseIdentity&ReportsJsonDepth)|(PostgresLink&ReportsDatabaseIdentity&ReportsJsonDepth) $link */
            return $link instanceof MysqlLink
                ? new MysqlReadReplicaLink($link, $replicas)
                : new PostgresReadReplicaLink($link, $replicas);
        });
    }

    private static function describeLink(mixed $link): string
    {
        return match (true) {
            $link instanceof MysqlLink => 'a MySQL link (' . $link::class . ')',
            $link instanceof PostgresLink => 'a PostgreSQL link (' . $link::class . ')',
            default => get_debug_type($link),
        };
    }

    private static function bindTransactionGuard(AppScope $app): void
    {
        // The scope resolving the binding is the one passed in, so the
        // cleanup lands on the unit of work that owns the guard.
        $app->bindRequestScoped(TransactionGuard::class, static function (RequestScope $scope): TransactionGuard {
            /** @var LoggerInterface $logger */
            $logger = $scope->get(LoggerInterface::class);
            $guard = new TransactionGuard($logger);
            $scope->onDispose($guard->rollbackDangling(...));

            return $guard;
        });
    }

    /**
     * One OrmFactoryRegistry per worker, built on first use from the
     * OrmMetadata bound when it is resolved (the framework's compiled
     * instance or an application's replacement) over the "db.{name}" link
     * of every connection an entity names, and of the default connection
     * whenever "db.default" is bound. Each scope's EntityManagerRegistry
     * is created on its first resolution, in the Fiber resolving it, and
     * its close() registered on that scope then. OrmFactory and
     * EntityManager resolve the default connection's entries of the two
     * registries on every lookup; the registry reports a missing one.
     *
     * With read replicas on any connection ($routed), OrmFactoryRegistry
     * and OrmFactory are declared request-scoped too; see
     * bindReadReplicaOrm().
     *
     * @param list<string> $routed the connections with read replicas
     */
    private static function bindOrm(AppScope $app, array $routed): void
    {
        $app->bind(OrmFactoryRegistry::class, static function (AppScope $app): OrmFactoryRegistry {
            /** @var OrmMetadata $metadata */
            $metadata = $app->get(OrmMetadata::class);
            $registry = $metadata->registry();

            return OrmFactoryRegistry::create(self::ormLinks($app, $registry->connections()), $registry);
        });

        $app->bindRequestScoped(EntityManagerRegistry::class, static function (RequestScope $scope): EntityManagerRegistry {
            /** @var OrmFactoryRegistry $factories */
            $factories = $scope->get(OrmFactoryRegistry::class);
            $managers = EntityManagerRegistry::create($factories);
            $scope->onDispose($managers->close(...));

            return $managers;
        });

        $app->bindRequestScoped(EntityManager::class, static function (RequestScope $scope): EntityManager {
            /** @var EntityManagerRegistry $managers */
            $managers = $scope->get(EntityManagerRegistry::class);

            return $managers->manager('default');
        }, shared: false);

        $app->bind(OrmFactory::class, static function (AppScope $app): OrmFactory {
            /** @var OrmFactoryRegistry $factories */
            $factories = $app->get(OrmFactoryRegistry::class);

            return $factories->factory('default');
        }, shared: false);

        if ($routed !== []) {
            self::bindReadReplicaOrm($app, $routed);
        }
    }

    /**
     * A request scope's OrmFactoryRegistry is the application scope's,
     * with the factory of every ORM connection whose "db.{name}" that
     * scope resolves to a read-replica link derived over that link; every
     * other scope gets the application scope's registry itself. So on a
     * safe request each manager reads through the request's link, and
     * OrmFactory::transaction() begins on it, which pins the request to
     * the primary before the session's first statement. The derived
     * factories belong to the request and go with its scope. OrmFactory
     * resolves the default connection's entry of the scope's registry, so
     * the same scope gets the same factory and its nested-session refusal.
     *
     * @param list<string> $routed the connections with read replicas
     */
    private static function bindReadReplicaOrm(AppScope $app, array $routed): void
    {
        $app->bindRequestScoped(OrmFactoryRegistry::class, static function (RequestScope $scope) use ($routed): OrmFactoryRegistry {
            $app = $scope->appScope();
            /** @var OrmFactoryRegistry $factories */
            $factories = $app->get(OrmFactoryRegistry::class);
            /** @var OrmMetadata $metadata */
            $metadata = $app->get(OrmMetadata::class);
            // Only connections the registry holds: resolving another
            // would open a lazy connection no entity uses.
            $connections = ['default', ...$metadata->registry()->connections()];
            $links = [];

            foreach (array_intersect($routed, $connections) as $connection) {
                $link = $scope->get("db.{$connection}");

                if ($link instanceof MysqlReadReplicaLink || $link instanceof PostgresReadReplicaLink) {
                    $links[$connection] = $link;
                }
            }

            return $links === [] ? $factories : $factories->on($links);
        });

        if (\in_array('default', $routed, true)) {
            $app->bindRequestScoped(OrmFactory::class, static function (RequestScope $scope): OrmFactory {
                /** @var OrmFactoryRegistry $factories */
                $factories = $scope->get(OrmFactoryRegistry::class);

                return $factories->factory('default');
            }, shared: false);
        }
    }

    /**
     * The "db.{name}" link of every connection an entity names, and of
     * the default connection whenever "db.default" is bound.
     *
     * @param list<string> $entityConnections
     *
     * @return array<string, MysqlLink|PostgresLink>
     */
    private static function ormLinks(AppScope $app, array $entityConnections): array
    {
        $links = [];

        foreach (['default', ...$entityConnections] as $connection) {
            $id = "db.{$connection}";

            if (!$app->has($id)) {
                if ($connection === 'default') {
                    continue;
                }

                throw DatabaseNotConfiguredException::forConnection(OrmFactoryRegistry::class, $connection);
            }

            $link = $app->get($id);

            if (!$link instanceof MysqlLink && !$link instanceof PostgresLink) {
                throw new LogicException(
                    "\"{$id}\" is bound to " . get_debug_type($link) . ', and the entities on the '
                    . "\"{$connection}\" connection need a MysqlLink or PostgresLink.",
                );
            }

            $links[$connection] = $link;
        }

        if (!isset($links['default']) && \in_array('default', $entityConnections, true)) {
            throw DatabaseNotConfiguredException::forOrm(OrmFactoryRegistry::class);
        }

        return $links;
    }
}
