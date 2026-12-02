<?php

declare(strict_types=1);

namespace Kinetis\Scheduler\Tests;

use Closure;
use DateTimeImmutable;
use Kinetis\Console\CommandRegistry;
use Kinetis\Scheduler\Attributes\Schedule;
use Kinetis\Scheduler\Exception\InvalidScheduleException;
use Kinetis\Scheduler\ScheduledCommand;
use Kinetis\Scheduler\ScheduleEntry;
use Kinetis\Scheduler\Tests\Fixtures\Project\FixtureCommands;
use Kinetis\Scheduler\Tests\Fixtures\Project\NightlyReport;
use Kinetis\Scheduler\Tests\Fixtures\Project\Schedules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ScheduleEntryTest extends TestCase
{
    /**
     * @return iterable<string, array{class-string, Schedule, string}>
     */
    public static function invalidDeclarations(): iterable
    {
        yield 'neither cron nor everySeconds' => [Schedules::class, new Schedule(command: 'fixture:ping'), 'exactly one of cron or everySeconds'];
        yield 'both cron and everySeconds' => [Schedules::class, new Schedule(cron: '* * * * *', everySeconds: 60, command: 'fixture:ping'), 'exactly one of cron or everySeconds'];
        yield 'a sixth cron field' => [Schedules::class, new Schedule(cron: '0 3 * * * 2027', command: 'fixture:ping'), 'exactly five fields'];
        yield 'a cron alias' => [Schedules::class, new Schedule(cron: '@daily', command: 'fixture:ping'), 'exactly five fields'];
        yield 'an out-of-range cron field' => [Schedules::class, new Schedule(cron: '61 * * * *', command: 'fixture:ping'), 'is not a valid cron expression'];
        yield 'a cron expression that never runs' => [Schedules::class, new Schedule(cron: '0 0 30 2 *', command: 'fixture:ping'), 'never runs'];
        yield 'an unknown timezone' => [Schedules::class, new Schedule(cron: '0 3 * * *', timezone: 'Mars/Olympus', command: 'fixture:ping'), '"Mars/Olympus" is not a timezone'];
        yield 'a timezone on an interval' => [Schedules::class, new Schedule(everySeconds: 60, timezone: 'Europe/Berlin', command: 'fixture:ping'), 'applies to a cron expression only'];
        yield 'an interval of zero' => [Schedules::class, new Schedule(everySeconds: 0, command: 'fixture:ping'), 'between 1 and 86400, got 0'];
        yield 'an interval over a day' => [Schedules::class, new Schedule(everySeconds: 86401, command: 'fixture:ping'), 'between 1 and 86400, got 86401'];
        yield 'an unknown command' => [Schedules::class, new Schedule(everySeconds: 60, command: 'fixture:missing'), 'no command named "fixture:missing"'];
        yield 'arguments for a command that takes none' => [Schedules::class, new Schedule(everySeconds: 60, command: 'fixture:ping', arguments: ['x']), '"fixture:ping" takes no arguments'];
        yield 'command arguments that are not strings' => [Schedules::class, new Schedule(everySeconds: 60, command: 'fixture:greet', arguments: [5]), 'must be a list of strings'];
        yield 'named command arguments' => [Schedules::class, new Schedule(everySeconds: 60, command: 'fixture:greet', arguments: ['name' => 'x']), 'must be a list of strings'];
        yield 'no command on a plain class' => [Schedules::class, new Schedule(everySeconds: 60), 'name a command, or put the attribute on a class that implements'];
        yield 'a command on a job' => [NightlyReport::class, new Schedule(everySeconds: 60, command: 'fixture:ping'), 'cannot also name a command'];
        yield 'an unknown job argument' => [NightlyReport::class, new Schedule(everySeconds: 60, arguments: ['colour' => 'red']), 'its constructor does not accept the arguments'];
        yield 'a job argument of the wrong type' => [NightlyReport::class, new Schedule(everySeconds: 60, arguments: ['limit' => 'ten']), 'its constructor does not accept the arguments'];
        yield 'an invalid queue name' => [NightlyReport::class, new Schedule(everySeconds: 60, queue: ''), 'queue'];
        yield 'a negative maxAttempts' => [NightlyReport::class, new Schedule(everySeconds: 60, maxAttempts: -1), 'maxAttempts'];
    }

    /**
     * @param class-string $class
     */
    #[DataProvider('invalidDeclarations')]
    public function test_the_build_rejects_an_invalid_declaration(string $class, Schedule $schedule, string $reason): void
    {
        try {
            ScheduleEntry::declare($class, $schedule, self::commands());
            self::fail('The declaration was accepted.');
        } catch (InvalidScheduleException $e) {
            self::assertStringStartsWith("#[Schedule] on {$class}: ", $e->getMessage());
            self::assertStringContainsString($reason, $e->getMessage());
        }
    }

    public function test_a_job_entry_carries_its_serialized_arguments_and_delivery_options(): void
    {
        $entry = ScheduleEntry::declare(
            NightlyReport::class,
            new Schedule(cron: '0 3 * * *', timezone: 'Europe/Berlin', arguments: ['format' => 'pdf'], queue: 'reports', maxAttempts: 3),
            self::commands(),
        );

        self::assertSame(NightlyReport::class, $entry->jobClass);
        self::assertNull($entry->command);
        self::assertSame(['format' => 'pdf', 'limit' => 10], $entry->arguments);
        self::assertSame('reports', $entry->queue);
        self::assertSame(3, $entry->maxAttempts);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $entry->id);
        self::assertEquals(new NightlyReport('pdf', 10), $entry->jobFor(0));
    }

    public function test_a_command_entry_resolves_the_command_and_pushes_a_scheduled_command(): void
    {
        $entry = ScheduleEntry::declare(Schedules::class, new Schedule(cron: '*/5 * * * *', command: 'fixture:greet', arguments: ['world']), self::commands());

        self::assertSame('fixture:greet', $entry->command);
        self::assertSame(FixtureCommands::class, $entry->commandClass);
        self::assertSame('greet', $entry->commandMethod);
        self::assertTrue($entry->takesArguments);
        self::assertSame('fixture:greet world', $entry->target());
        self::assertEquals(new ScheduledCommand($entry->id, '2026-12-02T03:05:00Z'), $entry->jobFor(1796180700));
    }

    public function test_the_entry_id_follows_target_arguments_expression_and_timezone_only(): void
    {
        $id = static fn (Schedule $schedule): string => ScheduleEntry::declare(Schedules::class, $schedule, self::commands())->id;
        $base = $id(new Schedule(cron: '0 3 * * *', command: 'fixture:greet', arguments: ['a']));

        self::assertSame($base, $id(new Schedule(cron: '0 3 * * *', command: 'fixture:greet', arguments: ['a'], queue: 'other', maxAttempts: 2)));
        self::assertNotSame($base, $id(new Schedule(cron: '0 3 * * *', command: 'fixture:greet', arguments: ['b'])));
        self::assertNotSame($base, $id(new Schedule(cron: '0 4 * * *', command: 'fixture:greet', arguments: ['a'])));
        self::assertNotSame($base, $id(new Schedule(cron: '0 3 * * *', timezone: 'Europe/Berlin', command: 'fixture:greet', arguments: ['a'])));
    }

    public function test_interval_slots_are_aligned_to_the_epoch_and_the_window_is_open_below_and_closed_above(): void
    {
        $entry = ScheduleEntry::declare(Schedules::class, new Schedule(everySeconds: 30, command: 'fixture:ping'), self::commands());

        self::assertSame([120, 150, 180], $entry->slotsBetween(95, 180));
        self::assertSame([150], $entry->slotsBetween(120, 179));
        self::assertSame([], $entry->slotsBetween(121, 149));
        self::assertSame(120, $entry->nextSlotAfter(90));
    }

    public function test_cron_slots_are_minute_aligned_in_utc_by_default(): void
    {
        $entry = ScheduleEntry::declare(Schedules::class, new Schedule(cron: '*/5 * * * *', command: 'fixture:ping'), self::commands());
        $at = self::utc('2026-12-02 03:05:00');

        self::assertSame([$at - 300, $at], $entry->slotsBetween($at - 301, $at));
        self::assertSame([$at], $entry->slotsBetween($at - 60, $at));
        self::assertSame([], $entry->slotsBetween($at, $at + 60));
    }

    /**
     * What dragonmantank/cron-expression does across Europe/Berlin's 2026
     * transitions, pinned as the scheduler's contract: 02:00 does not
     * exist on 29 March, and the run moves to the first minute after the
     * gap, 03:00 CEST; 02:00 happens twice on 25 October, and both
     * instants are slots.
     */
    public function test_daylight_saving_transitions_follow_the_cron_library(): void
    {
        $entry = ScheduleEntry::declare(Schedules::class, new Schedule(cron: '0 2 * * *', timezone: 'Europe/Berlin', command: 'fixture:ping'), self::commands());

        self::assertSame(
            [self::utc('2026-03-28 01:00:00'), self::utc('2026-03-29 01:00:00'), self::utc('2026-03-30 00:00:00')],
            $entry->slotsBetween(self::utc('2026-03-28 00:00:00'), self::utc('2026-03-30 12:00:00')),
        );
        self::assertSame(
            [self::utc('2026-10-24 00:00:00'), self::utc('2026-10-25 00:00:00'), self::utc('2026-10-25 01:00:00'), self::utc('2026-10-26 01:00:00')],
            $entry->slotsBetween(self::utc('2026-10-23 12:00:00'), self::utc('2026-10-26 12:00:00')),
        );
    }

    /**
     * @return Closure(): CommandRegistry
     */
    private static function commands(): Closure
    {
        return static function (): CommandRegistry {
            $registry = new CommandRegistry();
            $registry->register(FixtureCommands::class);

            return $registry;
        };
    }

    private static function utc(string $time): int
    {
        return new DateTimeImmutable($time . ' UTC')->getTimestamp();
    }
}
