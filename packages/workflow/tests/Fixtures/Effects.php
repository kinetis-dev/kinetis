<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Tests\Fixtures;

use Kinetis\Persistence\Contract\SqlLink;

/**
 * Records side effects in workflow_test_effects over a link of its own,
 * committed at once, so they survive the worker process that made them,
 * and ends that process where WORKFLOW_CRASH_AT names.
 */
final readonly class Effects
{
    public function __construct(private SqlLink $link) {}

    public function record(string $name): void
    {
        $this->link->execute('INSERT INTO workflow_test_effects (name) VALUES (?)', [$name]);
    }

    /**
     * No checkpoint and no COMMIT follow: the process ends here, as a
     * killed worker's would.
     */
    public function crashAt(string $name): void
    {
        if (getenv('WORKFLOW_CRASH_AT') === $name) {
            exit(1);
        }
    }
}
