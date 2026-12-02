<?php

declare(strict_types=1);

namespace Kinetis\Scheduler;

use Kinetis\Cache\CacheableDiscoveryInterface;
use Kinetis\Cache\DiscoveryContext;
use Kinetis\Cache\Exception\ArtifactValidation;
use Kinetis\Cache\Exception\InvalidCacheArtifactException;
use Kinetis\Console\CommandDiscovery;
use Kinetis\Console\CommandRegistry;
use Kinetis\Reflection\AttributeScope;
use Kinetis\Scheduler\Attributes\Schedule;
use Kinetis\Scheduler\Exception\InvalidScheduleException;
use Throwable;

/**
 * Every #[Schedule] declaration in the application and in installed
 * packages' scan roots, validated once when discovery compiles it.
 *
 * Declared as this package's `extra.kinetis` `discovery` class, so the
 * framework compiles it into `.kinetis-cache/compiled.php` with
 * `kinetis build` and binds the reconstructed instance on the
 * application scope. A declaration the build refuses throws
 * {@see InvalidScheduleException} from compile(), naming the class and
 * the rule.
 */
final readonly class ScheduleRegistry implements CacheableDiscoveryInterface
{
    /**
     * @param array<string, ScheduleEntry> $entries keyed by entry id
     */
    private function __construct(
        private array $entries,
    ) {}

    /**
     * @return list<ScheduleEntry>
     */
    public function entries(): array
    {
        return array_values($this->entries);
    }

    public function find(string $id): ?ScheduleEntry
    {
        return $this->entries[$id] ?? null;
    }

    #[\Override]
    public static function compile(DiscoveryContext $context): array
    {
        $commands = null;
        $commandRegistry = static function () use ($context, &$commands): CommandRegistry {
            return $commands ??= CommandDiscovery::discover($context);
        };

        /** @var array<string, ScheduleEntry> $entries */
        $entries = [];
        /** @var array<class-string, true> $seen */
        $seen = [];

        foreach ([...$context->projectClasses(), ...$context->packageClasses()] as $class) {
            if (isset($seen[$class])) {
                continue;
            }

            $seen[$class] = true;

            foreach (AttributeScope::reflect($class)->getAttributes(Schedule::class) as $attribute) {
                try {
                    $schedule = $attribute->newInstance();
                } catch (Throwable $e) {
                    throw InvalidScheduleException::forClass($class, $e->getMessage(), $e);
                }

                $entry = ScheduleEntry::declare($class, $schedule, $commandRegistry);

                if (isset($entries[$entry->id])) {
                    throw InvalidScheduleException::forClass(
                        $class,
                        "\"{$entry->target()}\" on \"{$entry->expression()}\" ({$entry->timezone}) is declared twice.",
                    );
                }

                $entries[$entry->id] = $entry;
            }
        }

        return ['entries' => array_map(
            static fn (ScheduleEntry $entry): array => $entry->toArray(),
            array_values($entries),
        )];
    }

    #[\Override]
    public static function fromArray(array $data): static
    {
        ArtifactValidation::exactKeys($data, 'ScheduleRegistry', ['entries']);

        $entries = [];

        foreach (ArtifactValidation::listOfArrays($data, 'ScheduleRegistry', 'entries') as $entryData) {
            $entry = ScheduleEntry::fromArray($entryData);

            if (isset($entries[$entry->id])) {
                throw InvalidCacheArtifactException::malformedEntry('ScheduleRegistry', "duplicate entry id \"{$entry->id}\"");
            }

            $entries[$entry->id] = $entry;
        }

        return new self($entries);
    }
}
