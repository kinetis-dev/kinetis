<?php

declare(strict_types=1);

namespace Kinetis\Scheduler;

use Kinetis\Console\CommandArguments;
use Kinetis\Console\Output;
use Kinetis\Container\RequestScope;
use Kinetis\Queue\Job;
use Kinetis\Scheduler\Exception\ScheduledCommandFailedException;
use Kinetis\Scheduler\Exception\UnknownScheduleEntryException;

/**
 * The job a scheduled command's slot is enqueued as. The worker runs the
 * command on the job's own request scope, with an Output on the worker
 * process's stdout and stderr bound there the way the console runner
 * binds one, and invokes it with the entry's arguments.
 *
 * A non-zero exit code throws ScheduledCommandFailedException, and a
 * command's own exception propagates, so the worker's retry and
 * failed-job handling applies to the run like any other job. An entry
 * id the running build does not declare throws
 * UnknownScheduleEntryException.
 */
final readonly class ScheduledCommand implements Job
{
    /**
     * @param string $slotAt the slot as a UTC ISO 8601 timestamp
     */
    public function __construct(
        public string $entryId,
        public string $slotAt,
    ) {}

    public function handle(RequestScope $scope, ScheduleRegistry $registry): void
    {
        $entry = $registry->find($this->entryId);

        if ($entry === null || $entry->command === null || $entry->commandClass === null || $entry->commandMethod === null) {
            throw UnknownScheduleEntryException::forId($this->entryId, $this->slotAt);
        }

        $scope->instance(Output::class, Output::forStreams(\STDOUT, \STDERR));

        /** @var object $controller */
        $controller = $scope->get($entry->commandClass);
        $method = $entry->commandMethod;

        /** @var list<string> $arguments */
        $arguments = $entry->arguments;

        // The registry found the entry's method on its class at discovery.
        $result = $entry->takesArguments
            ? $controller->{$method}(CommandArguments::parse($arguments)) // @phpstan-ignore method.dynamicName
            : $controller->{$method}(); // @phpstan-ignore method.dynamicName

        $exitCode = \is_int($result) ? $result : 0;

        if ($exitCode !== 0) {
            throw ScheduledCommandFailedException::forExitCode($entry->command, $this->slotAt, $exitCode);
        }
    }
}
