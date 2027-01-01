<?php

declare(strict_types=1);

namespace Kinetis\Scheduler;

use Closure;
use Cron\CronExpression;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Kinetis\Cache\Exception\ArtifactValidation;
use Kinetis\Cache\Exception\InvalidCacheArtifactException;
use Kinetis\Console\CommandRegistry;
use Kinetis\Queue\Exception\InvalidQueueArgumentException;
use Kinetis\Queue\Job;
use Kinetis\Queue\JobSerializer;
use Kinetis\Queue\QueueContract;
use Kinetis\Scheduler\Attributes\Schedule;
use Kinetis\Scheduler\Exception\InvalidScheduleException;
use RuntimeException;
use Throwable;

/**
 * One validated #[Schedule] declaration: what to enqueue, and when.
 *
 * A command entry carries the command's name, its resolved controller
 * class and method, and its argv; a job entry carries the job class and
 * its constructor arguments in JobSerializer's wire form, so the
 * compiled artifact holds plain data and the job is rebuilt for every
 * slot exactly as a worker rebuilds a popped one.
 *
 * A slot is a Unix timestamp. Cron slots are the run dates
 * dragonmantank/cron-expression reports in the entry's timezone,
 * daylight-saving transitions included; interval slots are the
 * multiples of $everySeconds.
 */
final readonly class ScheduleEntry
{
    public const int MAX_EVERY_SECONDS = 86400;

    private const string ARTIFACT_COMPONENT = 'ScheduleRegistry entry';

    private const array KEYS = [
        'id', 'jobClass', 'command', 'commandClass', 'commandMethod', 'takesArguments',
        'arguments', 'cron', 'everySeconds', 'timezone', 'queue', 'maxAttempts',
    ];

    /**
     * @param class-string<Job>|null $jobClass
     * @param list<string>|array<string, mixed> $arguments argv for a
     *     command, the job's serialized constructor arguments for a job
     */
    private function __construct(
        public string $id,
        public ?string $jobClass,
        public ?string $command,
        public ?string $commandClass,
        public ?string $commandMethod,
        public bool $takesArguments,
        public array $arguments,
        public ?string $cron,
        public ?int $everySeconds,
        public string $timezone,
        public string $queue,
        public ?int $maxAttempts,
    ) {}

    /**
     * Validates one declaration on $class. $commands is called only for a
     * command entry, so a build with no scheduled command never walks
     * the command registry.
     *
     * @param class-string $class
     * @param Closure(): CommandRegistry $commands
     * @throws InvalidScheduleException
     */
    public static function declare(string $class, Schedule $schedule, Closure $commands): self
    {
        self::assertTiming($class, $schedule);

        try {
            QueueContract::assertValidPushArguments(0, $schedule->queue, $schedule->maxAttempts);
        } catch (InvalidQueueArgumentException $e) {
            throw InvalidScheduleException::forClass($class, $e->getMessage(), $e);
        }

        if (is_a($class, Job::class, true)) {
            if ($schedule->command !== null) {
                throw InvalidScheduleException::forClass(
                    $class,
                    'a Job class schedules itself, so it cannot also name a command.',
                );
            }

            return self::job($class, $schedule);
        }

        if ($schedule->command === null) {
            throw InvalidScheduleException::forClass(
                $class,
                'name a command, or put the attribute on a class that implements ' . Job::class . '.',
            );
        }

        return self::command($class, $schedule, $commands());
    }

    /**
     * @param class-string<Job> $class
     */
    private static function job(string $class, Schedule $schedule): self
    {
        try {
            $job = new $class(...$schedule->arguments);
        } catch (Throwable $e) {
            throw InvalidScheduleException::forClass(
                $class,
                'its constructor does not accept the arguments: ' . $e->getMessage(),
                $e,
            );
        }

        try {
            $arguments = JobSerializer::serialize($job)['args'];
        } catch (Throwable $e) {
            throw InvalidScheduleException::forClass($class, $e->getMessage(), $e);
        }

        return new self(
            id: self::id($class, $arguments, $schedule),
            jobClass: $class,
            command: null,
            commandClass: null,
            commandMethod: null,
            takesArguments: false,
            arguments: $arguments,
            cron: $schedule->cron,
            everySeconds: $schedule->everySeconds,
            timezone: $schedule->timezone,
            queue: $schedule->queue,
            maxAttempts: $schedule->maxAttempts,
        );
    }

    private static function command(string $class, Schedule $schedule, CommandRegistry $commands): self
    {
        $name = (string) $schedule->command;
        $definition = $commands->findCommand($name);

        if ($definition === null) {
            throw InvalidScheduleException::forClass($class, "no command named \"{$name}\" exists.");
        }

        $arguments = $schedule->arguments;

        if (!array_is_list($arguments) || array_filter($arguments, is_string(...)) !== $arguments) {
            throw InvalidScheduleException::forClass(
                $class,
                "the arguments for \"{$name}\" must be a list of strings, as they would be typed on the command line.",
            );
        }

        if ($arguments !== [] && !$definition->takesArguments) {
            throw InvalidScheduleException::forClass($class, "\"{$name}\" takes no arguments.");
        }

        return new self(
            id: self::id($name, $arguments, $schedule),
            jobClass: null,
            command: $name,
            commandClass: $definition->controllerClass,
            commandMethod: $definition->controllerMethod,
            takesArguments: $definition->takesArguments,
            arguments: $arguments,
            cron: $schedule->cron,
            everySeconds: $schedule->everySeconds,
            timezone: $schedule->timezone,
            queue: $schedule->queue,
            maxAttempts: $schedule->maxAttempts,
        );
    }

    private static function assertTiming(string $class, Schedule $schedule): void
    {
        if (($schedule->cron === null) === ($schedule->everySeconds === null)) {
            throw InvalidScheduleException::forClass($class, 'give exactly one of cron or everySeconds.');
        }

        if ($schedule->everySeconds !== null) {
            if ($schedule->everySeconds < 1 || $schedule->everySeconds > self::MAX_EVERY_SECONDS) {
                throw InvalidScheduleException::forClass(
                    $class,
                    'everySeconds must be between 1 and ' . self::MAX_EVERY_SECONDS . ", got {$schedule->everySeconds}.",
                );
            }

            if ($schedule->timezone !== 'UTC') {
                throw InvalidScheduleException::forClass(
                    $class,
                    'a timezone applies to a cron expression only; everySeconds is aligned to the Unix epoch.',
                );
            }

            return;
        }

        $cron = (string) $schedule->cron;

        // The library accepts aliases such as @daily and reads a sixth
        // field as a year; neither is part of the five-field contract.
        $fields = preg_split('/\s+/', trim($cron), -1, PREG_SPLIT_NO_EMPTY);

        if ($fields === false || \count($fields) !== 5) {
            throw InvalidScheduleException::forClass(
                $class,
                "the cron expression \"{$cron}\" must have exactly five fields: minute, hour, day of month, month and day of week.",
            );
        }

        try {
            $timezone = new DateTimeZone($schedule->timezone);
        } catch (Throwable $e) {
            throw InvalidScheduleException::forClass($class, "\"{$schedule->timezone}\" is not a timezone.", $e);
        }

        try {
            $expression = new CronExpression($cron);
        } catch (InvalidArgumentException $e) {
            throw InvalidScheduleException::forClass($class, "\"{$cron}\" is not a valid cron expression: {$e->getMessage()}", $e);
        }

        try {
            $expression->getNextRunDate(new DateTimeImmutable('@0'), 0, false, $timezone->getName());
        } catch (RuntimeException $e) {
            throw InvalidScheduleException::forClass($class, "the cron expression \"{$cron}\" never runs.", $e);
        }
    }

    /**
     * A digest of what runs and when, so the same declaration keeps its
     * claims across deployments and two declarations never share them.
     *
     * @param list<string>|array<string, mixed> $arguments
     */
    private static function id(string $target, array $arguments, Schedule $schedule): string
    {
        $expression = $schedule->cron !== null ? "cron:{$schedule->cron}" : "every:{$schedule->everySeconds}";

        return hash('sha256', json_encode(
            [$target, $arguments, $expression, $schedule->timezone],
            JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION,
        ));
    }

    /**
     * Every slot in ($after, $upTo], oldest first.
     *
     * @return list<int>
     */
    public function slotsBetween(int $after, int $upTo): array
    {
        $slots = [];
        $slot = $this->nextSlotAfter($after);

        while ($slot <= $upTo) {
            $slots[] = $slot;
            $slot = $this->nextSlotAfter($slot);
        }

        return $slots;
    }

    /**
     * The first slot strictly after $after.
     */
    public function nextSlotAfter(int $after): int
    {
        if ($this->everySeconds !== null) {
            return intdiv($after, $this->everySeconds) * $this->everySeconds + $this->everySeconds;
        }

        return new CronExpression((string) $this->cron)
            ->getNextRunDate(new DateTimeImmutable("@{$after}"), 0, false, $this->timezone)
            ->getTimestamp();
    }

    /**
     * What gets pushed for $slot: the job itself, rebuilt from its wire
     * form, or the ScheduledCommand that runs the command on a worker.
     */
    public function jobFor(int $slot): Job
    {
        if ($this->jobClass !== null) {
            /** @var array<string, mixed> $arguments */
            $arguments = $this->arguments;

            return JobSerializer::deserializeJob($this->jobClass, $arguments);
        }

        return new ScheduledCommand($this->id, self::formatSlot($slot));
    }

    /**
     * The command line or job class this entry runs, for logs and
     * schedule:list.
     */
    public function target(): string
    {
        if ($this->command !== null) {
            /** @var list<string> $argv a command entry's arguments are its argv */
            $argv = $this->arguments;

            return implode(' ', [$this->command, ...$argv]);
        }

        return $this->arguments === []
            ? (string) $this->jobClass
            : $this->jobClass . ' ' . json_encode($this->arguments, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public function expression(): string
    {
        return $this->cron ?? "every {$this->everySeconds}s";
    }

    public static function formatSlot(int $slot): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $slot);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'jobClass' => $this->jobClass,
            'command' => $this->command,
            'commandClass' => $this->commandClass,
            'commandMethod' => $this->commandMethod,
            'takesArguments' => $this->takesArguments,
            'arguments' => $this->arguments,
            'cron' => $this->cron,
            'everySeconds' => $this->everySeconds,
            'timezone' => $this->timezone,
            'queue' => $this->queue,
            'maxAttempts' => $this->maxAttempts,
        ];
    }

    /**
     * @param array<array-key, mixed> $data
     * @throws InvalidCacheArtifactException
     */
    public static function fromArray(array $data): self
    {
        ArtifactValidation::exactKeys($data, self::ARTIFACT_COMPONENT, self::KEYS);

        $jobClass = ArtifactValidation::nullableString($data, self::ARTIFACT_COMPONENT, 'jobClass');
        $command = ArtifactValidation::nullableString($data, self::ARTIFACT_COMPONENT, 'command');
        $commandClass = ArtifactValidation::nullableString($data, self::ARTIFACT_COMPONENT, 'commandClass');
        $commandMethod = ArtifactValidation::nullableString($data, self::ARTIFACT_COMPONENT, 'commandMethod');
        $cron = ArtifactValidation::nullableString($data, self::ARTIFACT_COMPONENT, 'cron');
        $everySeconds = self::nullableInt($data, 'everySeconds');

        $isJob = $jobClass !== null && is_a($jobClass, Job::class, true)
            && $command === null && $commandClass === null && $commandMethod === null;
        $isCommand = $jobClass === null && $command !== null && $commandClass !== null && $commandMethod !== null;

        if ((!$isJob && !$isCommand) || ($cron === null) === ($everySeconds === null)) {
            throw InvalidCacheArtifactException::malformedEntry(self::ARTIFACT_COMPONENT, 'an entry that is neither one job nor one command on one schedule');
        }

        /** @var class-string<Job>|null $jobClass */
        return new self(
            id: ArtifactValidation::string($data, self::ARTIFACT_COMPONENT, 'id'),
            jobClass: $jobClass,
            command: $command,
            commandClass: $commandClass,
            commandMethod: $commandMethod,
            takesArguments: ArtifactValidation::bool($data, self::ARTIFACT_COMPONENT, 'takesArguments'),
            arguments: $isCommand
                ? ArtifactValidation::listOfStrings($data, self::ARTIFACT_COMPONENT, 'arguments')
                : ArtifactValidation::stringKeyedArray($data, self::ARTIFACT_COMPONENT, 'arguments'),
            cron: $cron,
            everySeconds: $everySeconds,
            timezone: ArtifactValidation::string($data, self::ARTIFACT_COMPONENT, 'timezone'),
            queue: ArtifactValidation::string($data, self::ARTIFACT_COMPONENT, 'queue'),
            maxAttempts: self::nullableInt($data, 'maxAttempts'),
        );
    }

    /**
     * @param array<array-key, mixed> $data
     * @throws InvalidCacheArtifactException
     */
    private static function nullableInt(array $data, string $field): ?int
    {
        $value = $data[$field] ?? null;

        if ($value !== null && !\is_int($value)) {
            throw InvalidCacheArtifactException::wrongFieldType(self::ARTIFACT_COMPONENT, $field, 'an int or null');
        }

        return $value;
    }
}
