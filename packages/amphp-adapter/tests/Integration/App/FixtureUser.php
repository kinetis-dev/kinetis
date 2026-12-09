<?php

declare(strict_types=1);

namespace Kinetis\AmphpAdapter\Tests\Integration\App;

use Kinetis\Http\CurrentUserInterface;

final readonly class FixtureUser implements CurrentUserInterface
{
    public function __construct(
        private string $id,
    ) {}

    #[\Override]
    public function id(): string
    {
        return $this->id;
    }
}
