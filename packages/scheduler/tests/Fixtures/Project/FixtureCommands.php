<?php

declare(strict_types=1);

namespace Kinetis\Scheduler\Tests\Fixtures\Project;

use Kinetis\Console\Attributes\Command;
use Kinetis\Console\CommandArguments;
use Kinetis\Console\Output;
use Kinetis\Scheduler\Tests\Fixtures\Journal;
use RuntimeException;

final readonly class FixtureCommands
{
    public function __construct(
        private Journal $journal,
        private Output $output,
    ) {}

    /**
     * Records its arguments and exits with --exit, 0 by default.
     */
    #[Command('fixture:greet')]
    public function greet(CommandArguments $arguments): int
    {
        $this->journal->record('greet ' . implode(' ', $arguments->all()) . ' output=' . $this->output::class);

        return (int) ($arguments->option('exit') ?? '0');
    }

    #[Command('fixture:ping')]
    public function ping(): void
    {
        $this->journal->record('ping');
    }

    #[Command('fixture:explode')]
    public function explode(): void
    {
        throw new RuntimeException('exploded');
    }
}
