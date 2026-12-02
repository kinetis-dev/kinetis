<?php

declare(strict_types=1);

namespace Kinetis\Scheduler\Tests;

use Kinetis\Console\CommandRegistry;
use Kinetis\Console\Output;
use Kinetis\Container\AppScope;
use Kinetis\Queue\JobInvoker;
use Kinetis\Queue\QueueWorker;
use Kinetis\Scheduler\Attributes\Schedule;
use Kinetis\Scheduler\Exception\ScheduledCommandFailedException;
use Kinetis\Scheduler\Exception\UnknownScheduleEntryException;
use Kinetis\Scheduler\ScheduledCommand;
use Kinetis\Scheduler\ScheduleEntry;
use Kinetis\Scheduler\ScheduleRegistry;
use Kinetis\Scheduler\Tests\Fixtures\InMemoryQueue;
use Kinetis\Scheduler\Tests\Fixtures\Journal;
use Kinetis\Scheduler\Tests\Fixtures\Project\FixtureCommands;
use Kinetis\Scheduler\Tests\Fixtures\Project\Schedules;
use Kinetis\Scheduler\Tests\Fixtures\RecordingLogger;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

final class ScheduledCommandTest extends TestCase
{
    private Journal $journal;

    private ?AppScope $app = null;

    protected function setUp(): void
    {
        $this->journal = new Journal();
    }

    protected function tearDown(): void
    {
        $this->app?->dispose();
    }

    public function test_the_command_runs_with_its_arguments_and_an_output_on_the_jobs_scope(): void
    {
        $entry = self::command('fixture:greet', ['world']);

        $this->invoke(new ScheduledCommand($entry->id, '2026-12-02T03:00:00Z'), $entry);

        self::assertSame(['greet world output=' . Output::class], $this->journal->events);
    }

    public function test_a_command_without_arguments_runs(): void
    {
        $entry = self::command('fixture:ping');

        $this->invoke(new ScheduledCommand($entry->id, '2026-12-02T03:00:00Z'), $entry);

        self::assertSame(['ping'], $this->journal->events);
    }

    public function test_a_non_zero_exit_code_throws(): void
    {
        $entry = self::command('fixture:greet', ['world', '--exit=3']);

        $this->expectException(ScheduledCommandFailedException::class);
        $this->expectExceptionMessage('Scheduled command "fixture:greet" for the 2026-12-02T03:00:00Z slot exited with code 3.');

        $this->invoke(new ScheduledCommand($entry->id, '2026-12-02T03:00:00Z'), $entry);
    }

    public function test_the_commands_own_exception_propagates(): void
    {
        $entry = self::command('fixture:explode');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('exploded');

        $this->invoke(new ScheduledCommand($entry->id, '2026-12-02T03:00:00Z'), $entry);
    }

    public function test_an_entry_id_this_build_does_not_declare_fails_clearly(): void
    {
        $this->expectException(UnknownScheduleEntryException::class);
        $this->expectExceptionMessage('No scheduled command with entry id "gone" exists in this build, so its 2026-12-02T03:00:00Z slot cannot run.');

        $this->invoke(new ScheduledCommand('gone', '2026-12-02T03:00:00Z'), self::command('fixture:ping'));
    }

    public function test_a_non_zero_exit_takes_the_workers_failure_path(): void
    {
        $entry = self::command('fixture:greet', ['--exit=2']);
        $app = $this->app($entry);
        $queue = new InMemoryQueue();
        $queue->push(new ScheduledCommand($entry->id, '2026-12-02T03:00:00Z'));

        new QueueWorker($app, $queue)->processNext(0);

        self::assertSame(['fail'], $queue->settled);
    }

    private function invoke(ScheduledCommand $job, ScheduleEntry $entry): void
    {
        $scope = $this->app($entry)->createRequestScope();

        try {
            JobInvoker::invoke($job, $scope);
        } finally {
            $scope->dispose();
        }
    }

    private function app(ScheduleEntry $entry): AppScope
    {
        $this->app = new AppScope();
        $this->app->instance(Journal::class, $this->journal);
        $this->app->instance(LoggerInterface::class, new RecordingLogger());
        $this->app->instance(ScheduleRegistry::class, ScheduleRegistry::fromArray(['entries' => [$entry->toArray()]]));
        $this->app->boot();

        return $this->app;
    }

    /**
     * @param list<string> $arguments
     */
    private static function command(string $name, array $arguments = []): ScheduleEntry
    {
        return ScheduleEntry::declare(
            Schedules::class,
            new Schedule(everySeconds: 60, command: $name, arguments: $arguments),
            static function (): CommandRegistry {
                $registry = new CommandRegistry();
                $registry->register(FixtureCommands::class);

                return $registry;
            },
        );
    }
}
