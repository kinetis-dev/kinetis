<?php

declare(strict_types=1);

namespace Kinetis\McpTasks\Tests\Fixtures;

use Kinetis\Http\CurrentUserInterface;

final readonly class TestUser implements CurrentUserInterface
{
    public function __construct(private int $id) {}

    #[\Override]
    public function id(): int
    {
        return $this->id;
    }
}
