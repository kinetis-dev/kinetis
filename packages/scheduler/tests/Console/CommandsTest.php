<?php

declare(strict_types=1);

namespace Kinetis\Scheduler\Tests\Console;

use InvalidArgumentException;
use Kinetis\Console\CommandArguments;
use Kinetis\Console\CommandRegistry;
use Kinetis\Console\Output;
use Kinetis\Container\AppScope;
use Kinetis\Persistence\Contract\SqlLink;
use Kinetis\Queue\QueueInterface;
use Kinetis\Queue\SyncQueue;
use Kinetis\Scheduler\Attributes\Schedule;
use Kinetis\Scheduler\Console\ListCommand;
use Kinetis\Scheduler\Console\RunCommand;
use Kinetis\Scheduler\Console\WorkCommand;
use Kinetis\Scheduler\ScheduleEntry;
use Kinetis\Scheduler\ScheduleRegistry;
use Kinetis\Scheduler\Tests\Fixtures\InMemoryClaimLink;
use Kinetis\Scheduler\Tests\Fixtures\InMemoryQueue;
use Kinetis\Scheduler\Tests\Fixtures\Project\NightlyReport;
use Kinetis\Scheduler\Tests\Fixtures\RecordingLogger;
use LogicException;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class CommandsTest extends TestCase
{
    /** @var resource */
    private $stdout;

    /** @var resource */
    private $stderr;

    private ?AppScope $app = null;

    protected function setUp(): void
    {
        $this->stdout = fopen('php://memory', 'r+') ?: throw new \RuntimeException('no memory stream');
        $this->stderr = fopen('php://memory', 'r+') ?: throw new \RuntimeException('no memory stream');
    }

    protected function tearDown(): void
    {
        $this->app?->dispose();
    }

    public function test_schedule_run_claims_the_minute_ending_at_the_given_time(): void
    {
        $queue = new InMemoryQueue();
        $link = new InMemoryClaimLink();
        $scope = $this->app($queue, $link)->createRequestScope();

        $exit = new RunCommand($scope)->run(CommandArguments::parse(['--at=1970-01-01T01:17:00+01:00']));

        self::assertSame(0, $exit);
        self::assertSame([self::entry()->id . '|1970-01-01 00:17:00'], array_keys($link->claims));
        self::assertCount(1, $queue->pushed);
    }

    public function test_schedule_run_rejects_a_time_that_is_not_rfc_3339(): void
    {
        $scope = $this->app(new InMemoryQueue(), new InMemoryClaimLink())->createRequestScope();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('--at must be an RFC 3339 time such as 2026-12-02T03:00:00Z, got "2026-12-02 03:00".');

        new RunCommand($scope)->run(CommandArguments::parse(['--at=2026-12-02 03:00']));
    }

    public function test_the_scheduler_needs_the_default_database_link(): void
    {
        $scope = $this->app(new InMemoryQueue(), null)->createRequestScope();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Set DB_CONNECTION');

        new RunCommand($scope)->run(CommandArguments::parse([]));
    }

    public function test_schedule_work_refuses_a_sync_queue(): void
    {
        $app = new AppScope();
        $this->bind($app, new InMemoryClaimLink());
        $app->bind(QueueInterface::class, static fn (AppScope $app): SyncQueue => new SyncQueue($app));
        $app->boot();
        $this->app = $app;

        $exit = new WorkCommand($app->createRequestScope(), $this->commandOutput())->run();

        self::assertSame(1, $exit);
        self::assertStringContainsString('the bound queue is a SyncQueue', $this->read($this->stderr));
        self::assertSame('', $this->read($this->stdout));
    }

    public function test_schedule_list_prints_each_entry_with_its_next_due_time_in_its_timezone(): void
    {
        $exit = new ListCommand(self::registry(self::berlinEntry()), $this->commandOutput())->run();

        self::assertSame(0, $exit);
        $printed = $this->read($this->stdout);
        self::assertStringContainsString(self::berlinEntry()->id, $printed);
        self::assertStringContainsString(NightlyReport::class . ' {"format":"csv","limit":10}', $printed);
        self::assertStringContainsString('0 3 * * *', $printed);
        self::assertStringContainsString('Europe/Berlin', $printed);
        self::assertMatchesRegularExpression('/\d{4}-\d{2}-\d{2}T0[23]:00:00\+0[12]:00/', $printed);
    }

    public function test_schedule_list_says_when_nothing_is_scheduled(): void
    {
        new ListCommand(self::registry(), $this->commandOutput())->run();

        self::assertSame("No #[Schedule] entries.\n", $this->read($this->stdout));
    }

    private function app(QueueInterface $queue, ?InMemoryClaimLink $link): AppScope
    {
        $app = new AppScope();
        $this->bind($app, $link);
        $app->instance(QueueInterface::class, $queue);
        $app->boot();

        return $this->app = $app;
    }

    private function bind(AppScope $app, ?InMemoryClaimLink $link): void
    {
        $app->instance(ScheduleRegistry::class, self::registry(self::entry()));
        $app->instance(LoggerInterface::class, new RecordingLogger());

        if ($link !== null) {
            $app->instance(SqlLink::class, $link);
        }
    }

    private static function entry(): ScheduleEntry
    {
        return ScheduleEntry::declare(
            NightlyReport::class,
            new Schedule(everySeconds: 60),
            static fn (): CommandRegistry => new CommandRegistry(),
        );
    }

    private static function berlinEntry(): ScheduleEntry
    {
        return ScheduleEntry::declare(
            NightlyReport::class,
            new Schedule(cron: '0 3 * * *', timezone: 'Europe/Berlin'),
            static fn (): CommandRegistry => new CommandRegistry(),
        );
    }

    private static function registry(ScheduleEntry ...$entries): ScheduleRegistry
    {
        return ScheduleRegistry::fromArray(['entries' => array_map(
            static fn (ScheduleEntry $entry): array => $entry->toArray(),
            $entries,
        )]);
    }

    private function commandOutput(): Output
    {
        return new Output($this->stdout, $this->stderr, false, false);
    }

    /**
     * @param resource $stream
     */
    private function read($stream): string
    {
        rewind($stream);

        return (string) stream_get_contents($stream);
    }
}
