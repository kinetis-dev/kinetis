<?php

declare(strict_types=1);

namespace Kinetis\Neuron\Tests\Durable;

use Kinetis\Container\AppScope;
use Kinetis\Neuron\Durable\AgentRuns;
use Kinetis\Queue\QueueWorker;
use Kinetis\Neuron\Durable\RunIndex;
use Kinetis\Neuron\Durable\SqlMessageStore;
use Kinetis\Neuron\Durable\SqlPersistence;
use Kinetis\Neuron\Tests\Fixtures\Durable\DurableHarness;
use Kinetis\Persistence\Contract\MysqlLink;
use Kinetis\Persistence\Contract\PostgresLink;
use Kinetis\QueueSql\SqlQueue;
use NeuronAI\Chat\Messages\Message;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Durable runs against a real database, the stub provider, and queue
 * worker processes (Fixtures/durable-worker.php) over SqlQueue.
 * Environment-gated; see {@see Backend}.
 */
abstract class DurableTestCase extends TestCase
{
    protected const int LEASE = 2;

    protected const int VISIBILITY = 3;

    protected static ProviderServer $provider;

    /** @var 'mysql'|'pgsql' */
    protected string $dialect = 'mysql';

    protected MysqlLink|PostgresLink|null $link = null;

    protected SqlQueue $queue;

    protected SqlMessageStore $messages;

    protected RunIndex $index;

    protected AgentRuns $runs;

    abstract protected static function providerPort(): int;

    public static function setUpBeforeClass(): void
    {
        self::$provider = new ProviderServer(static::providerPort());
    }

    public static function tearDownAfterClass(): void
    {
        self::$provider->stop();
    }

    protected function tearDown(): void
    {
        $this->link?->close();
        $this->link = null;
    }

    /**
     * @return iterable<string, array{'mysql'|'pgsql'}>
     */
    public static function dialects(): iterable
    {
        return Backend::dialects();
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    protected function boot(string $dialect, string $model = 'tool', int $lease = self::LEASE): void
    {
        $this->dialect = $dialect;
        $this->link?->close();
        $this->link = Backend::link($dialect);
        DurableHarness::migrate($this->link);
        $this->link->execute('DROP TABLE IF EXISTS kinetis_queue_jobs');
        /** @var \Kinetis\Migrations\Migration $migration */
        $migration = require \dirname(__DIR__, 2) . "/vendor/kinetis/queue-sql/resources/migrations/create_kinetis_queue_jobs_table.{$dialect}.php.stub";
        $migration->up($this->link);
        file_put_contents(self::$provider->log, '');

        $serializer = DurableHarness::serializer();
        $this->queue = new SqlQueue($this->link, self::VISIBILITY);
        $this->messages = new SqlMessageStore($this->link, $serializer);
        $this->index = new RunIndex($this->link);
        $this->runs = new AgentRuns(new SqlPersistence($this->link), $serializer, $this->messages, $this->index, $this->queue, $lease);
    }

    protected function harness(string $model = 'tool'): DurableHarness
    {
        return new DurableHarness($this->link, self::$provider->base, $model);
    }

    /**
     * Processes queued jobs in this process with a real QueueWorker, as
     * the worker script does, until the queue is empty.
     *
     * @return int the jobs processed
     */
    protected function work(string $model = 'tool', int $max = 20): int
    {
        $errors = new \ArrayObject();
        $app = new AppScope();
        $app->instance(LoggerInterface::class, new class ($errors) extends AbstractLogger {
            /** @param \ArrayObject<int, string> $errors */
            public function __construct(private readonly \ArrayObject $errors) {}

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                if ($level === 'error') {
                    $this->errors->append((string) $message);
                }
            }
        });
        $app->instance(DurableHarness::class, $this->harness($model));
        $app->instance(AgentRuns::class, $this->runs);
        $app->boot();
        $worker = new QueueWorker($app, $this->queue, retryBaseDelaySeconds: 1);

        $processed = 0;
        while ($processed < $max && $worker->processNext(1)) {
            $processed++;
        }
        $app->dispose();

        self::assertSame([], $errors->getArrayCopy(), 'no job failed');

        return $processed;
    }

    /**
     * Runs one worker process to its end and reports how it ended.
     *
     * @param array<string, string> $env
     * @return array{killed: bool, exit: int, stderr: string}
     */
    protected function worker(int $jobs = 1, ?string $kill = null, string $model = 'tool', int $lease = self::LEASE, array $env = []): array
    {
        $stderr = tempnam(sys_get_temp_dir(), 'durable-worker-') ?: throw new RuntimeException('No temp file.');
        $process = proc_open(
            ['php', \dirname(__DIR__) . '/Fixtures/durable-worker.php'],
            [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', $stderr, 'w']],
            $pipes,
            null,
            [
                'DURABLE_DIALECT' => $this->dialect,
                'DURABLE_PROVIDER' => self::$provider->base,
                'DURABLE_MODEL' => $model,
                'DURABLE_KILL' => $kill ?? '',
                'DURABLE_LEASE' => (string) $lease,
                'DURABLE_VISIBILITY' => (string) self::VISIBILITY,
                'DURABLE_JOBS' => (string) $jobs,
            ] + $env + getenv(),
        );

        if (!\is_resource($process)) {
            throw new RuntimeException('The worker did not start.');
        }

        $deadline = microtime(true) + 60;
        do {
            $status = proc_get_status($process);
            if (!$status['running']) {
                break;
            }
            usleep(20_000);
        } while (microtime(true) < $deadline);

        if ($status['running']) {
            proc_terminate($process, 9);
        }
        proc_close($process);
        $output = (string) file_get_contents($stderr);
        unlink($stderr);

        return [
            'killed' => $status['signaled'] && $status['termsig'] === 9,
            'exit' => $status['exitcode'],
            'stderr' => $output,
        ];
    }

    /**
     * @param array{killed: bool, exit: int, stderr: string} $worker
     */
    protected static function assertCleanExit(array $worker): void
    {
        self::assertFalse($worker['killed'], 'the worker was killed: ' . $worker['stderr']);
        self::assertSame(0, $worker['exit'], $worker['stderr']);
        self::assertStringNotContainsString('[error]', $worker['stderr']);
    }

    /**
     * @return list<string> each message's class and text, in thread order
     */
    protected function conversation(string $key): array
    {
        return array_map(
            static fn (Message $message): string => (new \ReflectionClass($message))->getShortName() . ': ' . (string) $message->getContent(),
            $this->messages->loadAll($this->runs->workflowId($key)),
        );
    }

    /**
     * How many sequence values the thread's appends consumed beyond its
     * rows: an append skipped as a duplicate still takes one, on MySQL's
     * auto-increment and on a Postgres sequence alike.
     */
    protected function skippedAppends(string $key): int
    {
        $row = $this->link?->execute(
            'SELECT COUNT(*) AS n, MIN(seq) AS lo, MAX(seq) AS hi FROM kinetis_neuron_messages WHERE thread_id = ?',
            [$this->runs->workflowId($key)],
        )->fetchRow() ?? [];

        return (int) $row['hi'] - (int) $row['lo'] + 1 - (int) $row['n'];
    }

    protected function indexRow(string $key): ?array
    {
        return $this->link?->execute(
            'SELECT status, due_at, updated_at FROM kinetis_neuron_run_index WHERE workflow_id = ?',
            [$this->runs->workflowId($key)],
        )->fetchRow();
    }

    protected function queued(): int
    {
        return (int) $this->link?->execute('SELECT COUNT(*) AS n FROM kinetis_queue_jobs')->fetchRow()['n'];
    }
}
