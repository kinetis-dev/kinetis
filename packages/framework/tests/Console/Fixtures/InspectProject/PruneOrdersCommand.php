<?php

declare(strict_types=1);

namespace Kinetis\Tests\Console\Fixtures\InspectProject;

use Kinetis\Console\Attributes\Command;

final class PruneOrdersCommand
{
    #[Command('orders:prune', description: 'Deletes abandoned orders')]
    public function run(): int
    {
        return 0;
    }
}
