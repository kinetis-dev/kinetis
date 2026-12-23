<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use Kinetis\Container\AppScope;
use Kinetis\Persistence\Contract\MysqlLink;
use Kinetis\Persistence\Contract\PostgresLink;
use Kinetis\Queue\QueueInterface;
use Kinetis\Queue\QueueWorker;
use Kinetis\QueueSql\SqlQueue;
use Kinetis\Workflow\Internal\WorkflowStore;
use Kinetis\Workflow\Tests\Fixtures\Effects;
use Kinetis\Workflow\Tests\Fixtures\Probe;
use Kinetis\Workflow\WorkflowEngine;
use Kinetis\Workflow\WorkflowRegistry;
use Kinetis\Workflow\Workflows;
use Kinetis\Workflow\WorkflowState;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * The engine, the client and a real QueueWorker over SqlQueue on one
 * database, wired the way PackageBootstrap wires them, with a clock that
 * $offset moves ahead of the system's.
 */
final class Harness
{
    public const string QUEUE = 'workflows';

    public int $offset = 0;

    public readonly Probe $probe;

    public readonly SqlQueue $queue;

    public readonly WorkflowStore $store;

    public readonly WorkflowEngine $engine;

    public readonly Workflows $workflows;

    /** @var \ArrayObject<int, string> every error-level log line */
    public readonly \ArrayObject $errors;

    private readonly AppScope $app;

    /**
     * @param array<string, class-string> $workflows by name
     */
    public function __construct(
        public readonly MysqlLink|PostgresLink $link,
        array $workflows,
        int $lease = 300,
        int $retryBaseDelaySeconds = 0,
        ?QueueInterface $queue = null,
        ?Effects $effects = null,
    ) {
        $this->probe = new Probe();
        $this->errors = new \ArrayObject();
        $this->queue = new SqlQueue($link, 2);
        $logger = new class ($this->errors) extends AbstractLogger {
            /** @param \ArrayObject<int, string> $errors */
            public function __construct(private readonly \ArrayObject $errors) {}

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                if ($level === 'error') {
                    $this->errors->append((string) $message);
                }
            }
        };
        $registry = WorkflowRegistry::fromArray(['workflows' => $workflows]);
        $this->store = new WorkflowStore(
            $link,
            $queue ?? $this->queue,
            $logger,
            self::QUEUE,
            fn (): DateTimeImmutable => new DateTimeImmutable('now', new DateTimeZone('UTC'))->modify("+{$this->offset} seconds"),
        );
        $this->engine = new WorkflowEngine($this->store, $registry, $logger, $lease, $retryBaseDelaySeconds);
        $this->workflows = new Workflows($this->store, $registry);

        $this->app = new AppScope();
        $this->app->instance(LoggerInterface::class, $logger);
        $this->app->instance(Probe::class, $this->probe);
        $this->app->instance(WorkflowEngine::class, $this->engine);

        if ($effects !== null) {
            $this->app->instance(Effects::class, $effects);
        }

        $this->app->boot();
    }

    /**
     * One delivery of the run's job, in a request scope of its own,
     * bypassing the queue.
     */
    public function execute(string $runId): void
    {
        $scope = $this->app->createRequestScope();

        try {
            $this->engine->execute($runId, $scope);
        } finally {
            $scope->dispose();
        }
    }

    /**
     * Processes queued jobs with a real QueueWorker until none is
     * available, and returns how many it processed.
     */
    public function work(int $max = 50): int
    {
        $worker = new QueueWorker($this->app, $this->queue);
        $processed = 0;

        while ($processed < $max && $worker->processNext(1, [self::QUEUE])) {
            $processed++;
        }

        return $processed;
    }

    /**
     * Works the queue until the run settles, for runs waiting on a
     * delayed continuation.
     */
    public function workUntilSettled(string $runId, int $timeoutSeconds = 20): void
    {
        $deadline = time() + $timeoutSeconds;

        while ($this->workflows->status($runId)?->state === WorkflowState::Running) {
            if (time() > $deadline) {
                throw new RuntimeException("Run {$runId} did not settle within {$timeoutSeconds} seconds.");
            }

            $this->work();
        }
    }

    public function count(string $sql, mixed ...$params): int
    {
        $row = $this->link->execute($sql, array_values($params))->fetchRow();

        return (int) ($row['n'] ?? 0);
    }

    public function jobs(): int
    {
        return $this->count('SELECT COUNT(*) AS n FROM kinetis_queue_jobs');
    }

    public function dispose(): void
    {
        $this->app->dispose();
    }
}
