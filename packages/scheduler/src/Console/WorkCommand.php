<?php

declare(strict_types=1);

namespace Kinetis\Scheduler\Console;

use Kinetis\Console\Attributes\Command;
use Kinetis\Console\Output;
use Kinetis\Container\RequestScope;
use Kinetis\Queue\QueueInterface;
use Kinetis\Queue\SyncQueue;
use Kinetis\Scheduler\Scheduler;

/**
 * The long-running scheduler: claims and enqueues due slots once a
 * second until SIGTERM or SIGINT, then returns 0. A claim or push that
 * fails throws, which exits non-zero so supervision restarts it; the
 * restarted scheduler's first pass covers the last minute.
 *
 * Refuses a SyncQueue binding, which would run every job inside the
 * scheduler loop.
 */
final readonly class WorkCommand
{
    public function __construct(
        private RequestScope $scope,
        private Output $output,
    ) {}

    #[Command('schedule:work', description: 'Claim and enqueue due #[Schedule] slots every second until SIGTERM or SIGINT.')]
    public function run(): int
    {
        $scheduler = Scheduler::fromScope($this->scope);

        if ($this->scope->get(QueueInterface::class) instanceof SyncQueue) {
            $this->output->error(
                'schedule:work needs a queue that stores jobs for queue:work, and the bound queue is a SyncQueue, '
                . 'which runs each job inline. Run schedule:run once a minute instead.',
            );

            return 1;
        }

        $this->output->line('Scheduler started.');

        if (!Scheduler::supportsGracefulShutdown()) {
            $this->output->error(
                'Warning: ext-pcntl is not loaded, so SIGTERM cannot stop this scheduler between ticks. '
                . 'Install pcntl to avoid that.',
            );
        }

        $scheduler->work();
        $this->output->line('Scheduler stopped.');

        return 0;
    }
}
