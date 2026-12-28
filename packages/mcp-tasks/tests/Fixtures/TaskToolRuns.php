<?php

declare(strict_types=1);

namespace Kinetis\McpTasks\Tests\Fixtures;

use Closure;

/** What the task tools ran, in order, across every continuation. */
final class TaskToolRuns
{
    /** @var list<string> */
    public static array $runs = [];

    /** @var (Closure(int): void)|null called at each of long_job's steps, before it reports */
    public static ?Closure $onStep = null;
}
