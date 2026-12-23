<?php

declare(strict_types=1);

namespace Kinetis\Workflow;

use Kinetis\Config\Config;
use Kinetis\Container\AppScope;
use Kinetis\Container\PackageBootstrapInterface;
use Kinetis\Persistence\Contract\MysqlLink;
use Kinetis\Persistence\Contract\PostgresLink;
use Kinetis\Queue\QueueContract;
use Kinetis\Queue\QueueInterface;
use Kinetis\Workflow\Internal\WorkflowStore;
use LogicException;
use Psr\Log\LoggerInterface;

/**
 * Declared via extra.kinetis and run ahead of the application's own
 * bootstrap.php. Binds Workflows and WorkflowEngine on the application
 * scope, both lazy and sharing one store, so a process that never
 * resolves them opens nothing:
 *
 * - the tables are on the "db.<name>" link of the connection
 *   WORKFLOW_DB_CONNECTION_NAME names, the default connection when it is
 *   unset or blank;
 * - continuations go to the bound QueueInterface, on the queue
 *   WORKFLOW_QUEUE names, `default` when unset;
 * - WORKFLOW_LEASE_SECONDS, 300 by default, is the run lease;
 * - a step's retries wait the queue worker's schedule over
 *   QUEUE_RETRY_BASE_DELAY_SECONDS, 5 by default.
 *
 * An application binding either class in its own bootstrap.php wins,
 * since that runs later.
 */
final class PackageBootstrap implements PackageBootstrapInterface
{
    #[\Override]
    public function register(AppScope $app, Config $config): void
    {
        $app->bind(WorkflowStore::class, static function (AppScope $app) use ($config): WorkflowStore {
            $connection = $config->string('WORKFLOW_DB_CONNECTION_NAME', '');

            if ($connection === '') {
                $connection = 'default';
            } else {
                QueueContract::assertValidConnectionName($connection, 'WORKFLOW_DB_CONNECTION_NAME');
            }

            if (!$app->has("db.{$connection}")) {
                throw new LogicException(
                    "kinetis/workflow keeps its runs on the \"{$connection}\" database connection, and \"db.{$connection}\" is not bound. "
                    . 'Configure that connection, or set WORKFLOW_DB_CONNECTION_NAME to one that is.',
                );
            }

            if (!$app->has(QueueInterface::class)) {
                throw new LogicException(
                    'kinetis/workflow runs every workflow in queue workers, and no queue is bound. Set QUEUE_CONNECTION, '
                    . 'or bind a QueueInterface in bootstrap.php.',
                );
            }

            $link = $app->get("db.{$connection}");

            if (!$link instanceof MysqlLink && !$link instanceof PostgresLink) {
                throw new LogicException("\"db.{$connection}\" must be a MySQL or Postgres link, got " . get_debug_type($link) . '.');
            }

            /** @var QueueInterface $queue */
            $queue = $app->get(QueueInterface::class);
            /** @var LoggerInterface $logger */
            $logger = $app->get(LoggerInterface::class);

            return new WorkflowStore($link, $queue, $logger, $config->string('WORKFLOW_QUEUE', 'default'));
        });

        $app->bind(Workflows::class, static function (AppScope $app): Workflows {
            /** @var WorkflowStore $store */
            $store = $app->get(WorkflowStore::class);
            /** @var WorkflowRegistry $registry */
            $registry = $app->get(WorkflowRegistry::class);

            return new Workflows($store, $registry);
        });

        $app->bind(WorkflowEngine::class, static function (AppScope $app) use ($config): WorkflowEngine {
            /** @var WorkflowStore $store */
            $store = $app->get(WorkflowStore::class);
            /** @var WorkflowRegistry $registry */
            $registry = $app->get(WorkflowRegistry::class);
            /** @var LoggerInterface $logger */
            $logger = $app->get(LoggerInterface::class);

            return new WorkflowEngine(
                $store,
                $registry,
                $logger,
                $config->int('WORKFLOW_LEASE_SECONDS', 300),
                $config->int('QUEUE_RETRY_BASE_DELAY_SECONDS', 5),
            );
        });
    }
}
