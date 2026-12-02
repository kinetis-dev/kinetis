<?php

declare(strict_types=1);

namespace Kinetis\Scheduler\Console;

use DateTimeImmutable;
use InvalidArgumentException;
use Kinetis\Console\Attributes\Command;
use Kinetis\Console\CommandArguments;
use Kinetis\Container\RequestScope;
use Kinetis\Scheduler\Scheduler;

/**
 * One scheduler pass, for an external timer that fires at least once a
 * minute: claims and enqueues the slots due in the minute up to now, or
 * up to --at=<RFC 3339 time>. Exits 1 when a job a SyncQueue ran inline
 * threw; a claim or push failure throws, which exits 1 as well.
 */
final readonly class RunCommand
{
    public function __construct(
        private RequestScope $scope,
    ) {}

    #[Command('schedule:run', description: 'Claim and enqueue the #[Schedule] slots due in the last minute. --at=<RFC 3339 time> ends the minute there.')]
    public function run(CommandArguments $arguments): int
    {
        $at = self::at($arguments);

        return Scheduler::fromScope($this->scope)->runOnce($at) ? 0 : 1;
    }

    private static function at(CommandArguments $arguments): int
    {
        if (!$arguments->hasOption('at')) {
            return time();
        }

        $value = (string) $arguments->option('at');
        $at = DateTimeImmutable::createFromFormat(DATE_RFC3339, $value);

        if ($at === false) {
            throw new InvalidArgumentException(
                "--at must be an RFC 3339 time such as 2026-12-02T03:00:00Z, got \"{$value}\".",
            );
        }

        return $at->getTimestamp();
    }
}
