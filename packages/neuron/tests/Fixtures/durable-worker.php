<?php

declare(strict_types=1);

/**
 * A queue worker process for the durable-run tests: a real QueueWorker
 * over SqlQueue, with the services wired as an application wires them.
 *
 * Environment: DURABLE_DIALECT (mysql or pgsql), DURABLE_PROVIDER (the
 * stub provider's base URL), DURABLE_MODEL, DURABLE_KILL (a
 * DurableHarness kill point), DURABLE_LEASE (seconds), DURABLE_VISIBILITY
 * (the queue's visibility timeout), and DURABLE_JOBS (how many jobs to
 * process before exiting). The worker exits early once the queue has been
 * empty for two seconds.
 */

use Kinetis\Container\AppScope;
use Kinetis\Neuron\Durable\AgentRuns;
use Kinetis\Neuron\Durable\RunIndex;
use Kinetis\Neuron\Durable\SqlMessageStore;
use Kinetis\Neuron\Durable\SqlPersistence;
use Kinetis\Neuron\Tests\Durable\Backend;
use Kinetis\Neuron\Tests\Fixtures\Durable\DurableHarness;
use Kinetis\Queue\QueueWorker;
use Kinetis\QueueSql\SqlQueue;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;

use function Kinetis\Async\concurrently;

require \dirname(__DIR__, 2) . '/vendor/autoload.php';

concurrently([static function (): void {
    $dialect = getenv('DURABLE_DIALECT') === 'pgsql' ? 'pgsql' : 'mysql';
    $link = Backend::link($dialect);
    $kill = getenv('DURABLE_KILL');
    $harness = new DurableHarness(
        $link,
        (string) getenv('DURABLE_PROVIDER'),
        getenv('DURABLE_MODEL') ?: 'tool',
        $kill === false || $kill === '' ? null : $kill,
    );

    $serializer = DurableHarness::serializer();
    $queue = new SqlQueue($link, (int) (getenv('DURABLE_VISIBILITY') ?: 300));
    $runs = new AgentRuns(
        new SqlPersistence($link),
        $serializer,
        new SqlMessageStore($link, $serializer),
        new RunIndex($link),
        $queue,
        (int) (getenv('DURABLE_LEASE') ?: 300),
    );

    $app = new AppScope();
    $app->instance(LoggerInterface::class, new class extends AbstractLogger {
        public function log($level, \Stringable|string $message, array $context = []): void
        {
            $exception = $context['exception'] ?? null;
            fwrite(STDERR, "[{$level}] {$message}" . ($exception instanceof \Throwable ? ' ' . $exception : '') . "\n");
        }
    });
    $app->instance(DurableHarness::class, $harness);
    $app->instance(AgentRuns::class, $runs);
    $app->boot();

    $worker = new QueueWorker($app, $queue, retryBaseDelaySeconds: 1);
    $jobs = (int) (getenv('DURABLE_JOBS') ?: 1);

    for ($done = 0; $done < $jobs;) {
        if ($worker->processNext(2)) {
            $done++;
        } else {
            break;
        }
    }

    $link->close();
}]);
