<?php

declare(strict_types=1);

namespace Kinetis\Scheduler\Tests;

use Kinetis\Console\CommandRegistry;
use Kinetis\Container\AppScope;
use Kinetis\Persistence\Exception\QueryException;
use Kinetis\Queue\SyncQueue;
use Kinetis\Scheduler\Attributes\Schedule;
use Kinetis\Scheduler\ScheduleEntry;
use Kinetis\Scheduler\Scheduler;
use Kinetis\Scheduler\ScheduleRegistry;
use Kinetis\Scheduler\Tests\Fixtures\InMemoryClaimLink;
use Kinetis\Scheduler\Tests\Fixtures\InMemoryQueue;
use Kinetis\Scheduler\Tests\Fixtures\Journal;
use Kinetis\Scheduler\Tests\Fixtures\Project\NightlyReport;
use Kinetis\Scheduler\Tests\Fixtures\RecordingLogger;
use Kinetis\Scheduler\Tests\Fixtures\ThrowingJob;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SchedulerTest extends TestCase
{
    public function test_a_pass_enqueues_each_slot_of_the_last_minute_once(): void
    {
        $entry = self::job(NightlyReport::class, new Schedule(everySeconds: 20, queue: 'reports', maxAttempts: 2));
        $link = new InMemoryClaimLink();
        $queue = new InMemoryQueue();
        $logger = new RecordingLogger();
        $scheduler = new Scheduler(self::registry($entry), $link, $queue, $logger);

        self::assertTrue($scheduler->runOnce(1000));
        self::assertTrue($scheduler->runOnce(1000));

        self::assertSame(
            ["{$entry->id}|1970-01-01 00:16:00", "{$entry->id}|1970-01-01 00:16:20", "{$entry->id}|1970-01-01 00:16:40"],
            array_keys($link->claims),
        );
        self::assertCount(3, $queue->pushed);
        self::assertSame('reports', $queue->pushed[0]['queue']);
        self::assertSame(2, $queue->pushed[0]['maxAttempts']);
        self::assertCount(3, $logger->at('info'));
        self::assertSame('1970-01-01T00:16:00Z', $logger->at('info')[0]['context']['slot']);
    }

    public function test_a_slot_another_scheduler_claimed_is_skipped_without_a_push(): void
    {
        $entry = self::job(NightlyReport::class, new Schedule(everySeconds: 60));
        $link = new InMemoryClaimLink();
        $link->claims["{$entry->id}|1970-01-01 00:17:00"] = '1970-01-01 00:17:00';
        $queue = new InMemoryQueue();
        $logger = new RecordingLogger();

        self::assertTrue(new Scheduler(self::registry($entry), $link, $queue, $logger)->runOnce(1020));

        self::assertSame([], $queue->pushed);
        self::assertSame([], $logger->records);
        self::assertSame(1, $link->rollbacks);
    }

    public function test_a_failed_push_rolls_the_claim_back_and_throws(): void
    {
        $entry = self::job(NightlyReport::class, new Schedule(everySeconds: 60));
        $link = new InMemoryClaimLink();
        $queue = new InMemoryQueue();
        $queue->failPushWith = new RuntimeException('queue down');
        $scheduler = new Scheduler(self::registry($entry), $link, $queue, new RecordingLogger());

        try {
            $scheduler->runOnce(1020);
            self::fail('The push failure was swallowed.');
        } catch (RuntimeException $e) {
            self::assertSame('queue down', $e->getMessage());
        }

        self::assertSame([], $link->claims);
        self::assertSame(1, $link->rollbacks);

        $queue->failPushWith = null;
        $scheduler->runOnce(1020);

        self::assertCount(1, $queue->pushed, 'the slot is claimable again once the claim rolled back');
    }

    public function test_a_claim_failure_other_than_a_unique_violation_propagates(): void
    {
        $entry = self::job(NightlyReport::class, new Schedule(everySeconds: 60));
        $link = new InMemoryClaimLink();
        $link->failInsertWith = new QueryException('Deadlock found', '', null, 1213, '40001');

        $this->expectExceptionObject($link->failInsertWith);

        new Scheduler(self::registry($entry), $link, new InMemoryQueue(), new RecordingLogger())->runOnce(1020);
    }

    public function test_each_claim_deletes_the_entrys_claims_more_than_a_day_older_than_its_slot(): void
    {
        $entry = self::job(NightlyReport::class, new Schedule(everySeconds: 60));
        $other = self::job(NightlyReport::class, new Schedule(everySeconds: 120));
        $link = new InMemoryClaimLink();
        $slot = 200 * 86400;
        $link->claims["{$entry->id}|" . gmdate('Y-m-d H:i:s', $slot - 86460)] = 'old';
        $link->claims["{$entry->id}|" . gmdate('Y-m-d H:i:s', $slot - 86400)] = 'a day old';
        $link->claims["{$other->id}|" . gmdate('Y-m-d H:i:s', $slot - 90000)] = 'another entry';

        new Scheduler(self::registry($entry), $link, new InMemoryQueue(), new RecordingLogger())->runOnce($slot);

        self::assertSame(['a day old', 'another entry'], array_values(array_diff_key($link->claims, ["{$entry->id}|" . gmdate('Y-m-d H:i:s', $slot) => true])));
        self::assertContains('delete before ' . gmdate('Y-m-d H:i:s', $slot - 86400), $link->journal->events);
    }

    public function test_with_a_sync_queue_the_claim_commits_before_the_job_runs(): void
    {
        $journal = new Journal();
        $entry = self::job(NightlyReport::class, new Schedule(everySeconds: 60, arguments: ['format' => 'pdf']));
        $link = new InMemoryClaimLink($journal);

        $ran = new Scheduler(self::registry($entry), $link, new SyncQueue(self::app($journal)), new RecordingLogger())->runOnce(1020);

        self::assertTrue($ran);
        self::assertSame(['insert 1970-01-01 00:17:00', 'delete before 1969-12-31 00:17:00', 'commit', 'report pdf 10'], $journal->events);
    }

    public function test_a_job_that_throws_under_a_sync_queue_keeps_its_claim_and_fails_the_pass(): void
    {
        $journal = new Journal();
        $throwing = self::job(ThrowingJob::class, new Schedule(everySeconds: 60));
        $report = self::job(NightlyReport::class, new Schedule(everySeconds: 60));
        $link = new InMemoryClaimLink($journal);
        $logger = new RecordingLogger();

        $ran = new Scheduler(self::registry($throwing, $report), $link, new SyncQueue(self::app($journal)), $logger)->runOnce(1020);

        self::assertFalse($ran);
        self::assertCount(2, $link->claims);
        self::assertContains('throwing job ran', $journal->events);
        self::assertContains('report csv 10', $journal->events, 'a failing job does not stop the other slots');
        self::assertCount(1, $logger->at('error'));
        self::assertSame('job failed', $logger->at('error')[0]['context']['message']);
    }

    public function test_work_covers_the_last_minute_at_startup_then_each_tick_and_logs_dropped_slots(): void
    {
        $entry = self::job(NightlyReport::class, new Schedule(everySeconds: 60));
        $start = 1_000 * 60;
        $time = $start + 10;
        $queue = new InMemoryQueue();
        $logger = new RecordingLogger();
        $scheduler = new Scheduler(self::registry($entry), new InMemoryClaimLink(), $queue, $logger, static function () use (&$time): int {
            return $time;
        });

        $queue->onPush = static function () use (&$time, $start, $queue, $scheduler): void {
            if (\count($queue->pushed) === 1) {
                // The process stalls for two minutes before its next tick.
                $time = $start + 130;
            } else {
                $scheduler->stop();
            }
        };

        $scheduler->work();

        // Startup covered ($start - 50, $start + 10]; the next tick covers
        // only ($start + 70, $start + 130] and drops ($start + 10, $start + 70].
        self::assertCount(2, $queue->pushed);
        self::assertCount(2, $logger->at('info'));
        self::assertSame(ScheduleEntry::formatSlot($start), $logger->at('info')[0]['context']['slot']);
        self::assertSame(ScheduleEntry::formatSlot($start + 120), $logger->at('info')[1]['context']['slot']);
        self::assertCount(1, $logger->at('warning'));
        self::assertSame(
            ['from' => ScheduleEntry::formatSlot($start + 10), 'to' => ScheduleEntry::formatSlot($start + 70)],
            $logger->at('warning')[0]['context'],
        );
    }

    public function test_work_stops_between_ticks_on_sigterm(): void
    {
        if (!Scheduler::supportsGracefulShutdown() || !\function_exists('posix_kill')) {
            self::markTestSkipped('Needs ext-pcntl and ext-posix.');
        }

        $entry = self::job(NightlyReport::class, new Schedule(everySeconds: 60));
        $queue = new InMemoryQueue();
        $queue->onPush = static function (): void {
            posix_kill(getmypid(), \SIGTERM);
        };
        $scheduler = new Scheduler(self::registry($entry), new InMemoryClaimLink(), $queue, new RecordingLogger(), static fn (): int => 60_000);

        try {
            $scheduler->work();
        } finally {
            pcntl_signal(\SIGTERM, \SIG_DFL);
            pcntl_signal(\SIGINT, \SIG_DFL);
        }

        self::assertCount(1, $queue->pushed);
    }

    /**
     * @param class-string $class
     */
    private static function job(string $class, Schedule $schedule): ScheduleEntry
    {
        return ScheduleEntry::declare($class, $schedule, static fn (): CommandRegistry => new CommandRegistry());
    }

    private static function registry(ScheduleEntry ...$entries): ScheduleRegistry
    {
        return ScheduleRegistry::fromArray(['entries' => array_map(
            static fn (ScheduleEntry $entry): array => $entry->toArray(),
            $entries,
        )]);
    }

    private static function app(Journal $journal): AppScope
    {
        $app = new AppScope();
        $app->instance(Journal::class, $journal);
        $app->boot();

        return $app;
    }
}
