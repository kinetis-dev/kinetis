<?php

declare(strict_types=1);

namespace Kinetis\McpTasks\Tests\Fixtures;

use Kinetis\Http\CurrentUserInterface;
use Kinetis\McpTasks\TaskUserResolver;

/** Knows the users whose ids it was given; every other id is gone. */
final readonly class TestUserResolver implements TaskUserResolver
{
    /**
     * @param list<int> $known
     */
    public function __construct(private array $known) {}

    #[\Override]
    public function resolve(string $class, string|int $id): ?CurrentUserInterface
    {
        return $class === TestUser::class && \is_int($id) && \in_array($id, $this->known, true) ? new TestUser($id) : null;
    }
}
