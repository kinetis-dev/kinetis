<?php

declare(strict_types=1);

namespace Kinetis\McpTasks\Tests\Fixtures;

use Kinetis\Http\CurrentUserInterface;
use Kinetis\Mcp\Attributes\McpTool;
use Kinetis\Mcp\TaskSupport;

/**
 * Reports the caller it runs as: the CurrentUserInterface its scope
 * resolves, constructor-injected as a tool injects it.
 */
final readonly class WhoAmITool
{
    public function __construct(private CurrentUserInterface $user) {}

    #[McpTool(name: 'whoami', description: 'Reports the caller it runs as', task: TaskSupport::Optional)]
    public function whoami(): array
    {
        TaskToolRuns::$runs[] = 'whoami';

        return ['user' => $this->user->id()];
    }
}
