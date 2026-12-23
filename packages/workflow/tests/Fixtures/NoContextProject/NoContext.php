<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Tests\Fixtures\NoContextProject;

use Kinetis\Workflow\Attributes\Workflow;

#[Workflow('test.no-context')]
final readonly class NoContext
{
    public function run(string $order): void {}
}
