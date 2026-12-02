<?php

declare(strict_types=1);

namespace Kinetis\Scheduler\Tests;

use Kinetis\Cache\DiscoveryContext;
use Kinetis\Cache\Exception\CacheArtifactExceptionInterface;
use Kinetis\Scheduler\Exception\InvalidScheduleException;
use Kinetis\Scheduler\ScheduleEntry;
use Kinetis\Scheduler\ScheduleRegistry;
use Kinetis\Scheduler\Tests\Fixtures\DuplicateProject\Twice;
use Kinetis\Scheduler\Tests\Fixtures\Project\NightlyReport;
use PHPUnit\Framework\TestCase;

final class ScheduleRegistryTest extends TestCase
{
    public function test_compile_finds_every_declaration_and_round_trips_through_exported_data(): void
    {
        $data = ScheduleRegistry::compile(new DiscoveryContext(__DIR__ . '/Fixtures/Project'));

        // Written and read back the way the compiled artifact is.
        $file = tempnam(sys_get_temp_dir(), 'schedule');
        self::assertIsString($file);
        file_put_contents($file, '<?php return ' . var_export($data, true) . ';');
        $exported = require $file;
        unlink($file);
        self::assertIsArray($exported);
        $registry = ScheduleRegistry::fromArray($exported);

        $targets = array_map(static fn (ScheduleEntry $entry): string => $entry->target(), $registry->entries());
        sort($targets);

        self::assertSame(
            [NightlyReport::class . ' {"format":"pdf","limit":10}', 'fixture:greet world', 'fixture:ping'],
            $targets,
        );

        foreach ($registry->entries() as $entry) {
            self::assertSame($entry, $registry->find($entry->id));
        }

        self::assertNull($registry->find(str_repeat('0', 64)));
    }

    public function test_compile_rejects_the_same_declaration_twice(): void
    {
        $this->expectException(InvalidScheduleException::class);
        $this->expectExceptionMessage('#[Schedule] on ' . Twice::class . ': "' . Twice::class . '" on "every 60s" (UTC) is declared twice.');

        ScheduleRegistry::compile(new DiscoveryContext(__DIR__ . '/Fixtures/DuplicateProject'));
    }

    public function test_from_array_rejects_a_duplicate_entry_id(): void
    {
        $entry = ScheduleRegistry::compile(new DiscoveryContext(__DIR__ . '/Fixtures/Project'))['entries'][0];

        $this->expectException(CacheArtifactExceptionInterface::class);

        ScheduleRegistry::fromArray(['entries' => [$entry, $entry]]);
    }

    public function test_from_array_rejects_an_entry_that_is_both_a_job_and_a_command(): void
    {
        /** @var list<array<string, mixed>> $entries */
        $entries = ScheduleRegistry::compile(new DiscoveryContext(__DIR__ . '/Fixtures/Project'))['entries'];
        $command = array_values(array_filter($entries, static fn (array $entry): bool => $entry['command'] !== null))[0];

        $this->expectException(CacheArtifactExceptionInterface::class);

        ScheduleRegistry::fromArray(['entries' => [[...$command, 'jobClass' => NightlyReport::class]]]);
    }

    public function test_from_array_rejects_a_missing_field(): void
    {
        $entry = ScheduleRegistry::compile(new DiscoveryContext(__DIR__ . '/Fixtures/Project'))['entries'][0];
        unset($entry['timezone']);

        $this->expectException(CacheArtifactExceptionInterface::class);

        ScheduleRegistry::fromArray(['entries' => [$entry]]);
    }
}
