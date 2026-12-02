<?php

declare(strict_types=1);

namespace Kinetis\Scheduler\Tests\Integration;

use Kinetis\Console\CommandRegistry;
use Kinetis\Persistence\Contract\MysqlLink;
use Kinetis\Persistence\Contract\PostgresLink;
use Kinetis\Scheduler\Attributes\Schedule;
use Kinetis\Scheduler\ScheduleEntry;
use Kinetis\Scheduler\Scheduler;
use Kinetis\Scheduler\ScheduleRegistry;
use Kinetis\Scheduler\Tests\Fixtures\InMemoryQueue;
use Kinetis\Scheduler\Tests\Fixtures\Project\NightlyReport;
use Kinetis\Scheduler\Tests\Fixtures\RecordingLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function Kinetis\Async\concurrently;

/**
 * The claim table from the shipped stubs on MySQL (or MariaDB) and
 * Postgres. Environment-gated; see {@see Backend}.
 */
final class ScheduleClaimsTest extends TestCase
{
    /** @var list<MysqlLink|PostgresLink> */
    private array $links = [];

    protected function tearDown(): void
    {
        foreach ($this->links as $link) {
            $link->close();
        }

        $this->links = [];
    }

    /**
     * @return iterable<string, array{'mysql'|'pgsql'}>
     */
    public static function dialects(): iterable
    {
        yield 'MySQL family' => ['mysql'];
        yield 'Postgres' => ['pgsql'];
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_two_schedulers_racing_for_the_same_slots_claim_and_push_each_once(string $dialect): void
    {
        $setup = $this->link($dialect);
        Backend::migrate($setup, Backend::claimStubs(), 'kinetis_schedule_claims');
        $registry = self::registry();
        $first = new InMemoryQueue();
        $second = new InMemoryQueue();
        $a = new Scheduler($registry, $this->link($dialect), $first, new RecordingLogger());
        $b = new Scheduler($registry, $this->link($dialect), $second, new RecordingLogger());

        concurrently([
            static fn (): bool => $a->runOnce(1_800_000_000),
            static fn (): bool => $b->runOnce(1_800_000_000),
        ]);

        // (1_799_999_940, 1_800_000_000] holds six ten-second slots.
        self::assertSame(6, self::rowCount($setup, 'SELECT COUNT(*) AS n FROM kinetis_schedule_claims'));
        self::assertSame(6, \count($first->pushed) + \count($second->pushed));
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_a_failed_push_leaves_no_claim(string $dialect): void
    {
        $link = $this->link($dialect);
        Backend::migrate($link, Backend::claimStubs(), 'kinetis_schedule_claims');
        $queue = new InMemoryQueue();
        $queue->failPushWith = new RuntimeException('queue down');

        try {
            new Scheduler(self::registry(), $link, $queue, new RecordingLogger())->runOnce(1_800_000_000);
            self::fail('The push failure was swallowed.');
        } catch (RuntimeException $e) {
            self::assertSame('queue down', $e->getMessage());
        }

        self::assertSame(0, self::rowCount($link, 'SELECT COUNT(*) AS n FROM kinetis_schedule_claims'));
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_slots_are_stored_as_utc_and_claims_older_than_a_day_are_deleted(string $dialect): void
    {
        $link = $this->link($dialect);
        Backend::migrate($link, Backend::claimStubs(), 'kinetis_schedule_claims');
        $registry = self::registry();
        $id = $registry->entries()[0]->id;
        $link->execute(
            'INSERT INTO kinetis_schedule_claims (entry_id, slot_at, claimed_at) VALUES (?, ?, ?), (?, ?, ?)',
            [$id, '2027-01-14 07:59:00', '2027-01-14 07:59:00', $id, '2027-01-14 08:00:00', '2027-01-14 08:00:00'],
        );

        new Scheduler($registry, $link, new InMemoryQueue(), new RecordingLogger())->runOnce(1_800_000_000);

        $oldest = $link->execute('SELECT MIN(slot_at) AS slot FROM kinetis_schedule_claims')->fetchRow();
        self::assertSame('2027-01-14 08:00:00', (string) ($oldest['slot'] ?? null), 'the claim a day and a minute old is gone');
        self::assertSame(7, self::rowCount($link, 'SELECT COUNT(*) AS n FROM kinetis_schedule_claims'));
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    private function link(string $dialect): MysqlLink|PostgresLink
    {
        return $this->links[] = Backend::link($dialect);
    }

    private static function rowCount(MysqlLink|PostgresLink $link, string $sql): int
    {
        return (int) ($link->execute($sql)->fetchRow()['n'] ?? -1);
    }

    private static function registry(): ScheduleRegistry
    {
        $entry = ScheduleEntry::declare(
            NightlyReport::class,
            new Schedule(everySeconds: 10),
            static fn (): CommandRegistry => new CommandRegistry(),
        );

        return ScheduleRegistry::fromArray(['entries' => [$entry->toArray()]]);
    }
}
