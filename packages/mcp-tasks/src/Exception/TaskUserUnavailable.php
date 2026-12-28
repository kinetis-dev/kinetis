<?php

declare(strict_types=1);

namespace Kinetis\McpTasks\Exception;

use RuntimeException;

/**
 * Fails a task whose caller cannot be restored, before any tool code
 * runs: no TaskUserResolver is bound, or it found no such user.
 */
final class TaskUserUnavailable extends RuntimeException
{
    public static function noResolver(string $taskId): self
    {
        return new self("MCP task {$taskId} was started by an authenticated caller, and no TaskUserResolver is bound to restore it.");
    }

    public static function notFound(string $taskId): self
    {
        return new self("MCP task {$taskId}'s caller could not be restored.");
    }
}
