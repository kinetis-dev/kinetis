<?php

declare(strict_types=1);

namespace Kinetis\Scheduler\Tests\Fixtures;

/**
 * One ordered record shared by the fake claim table, the fake queue and
 * the fixture jobs and commands, so a test can assert what happened in
 * which order.
 */
final class Journal
{
    /** @var list<string> */
    public array $events = [];

    public function record(string $event): void
    {
        $this->events[] = $event;
    }
}
