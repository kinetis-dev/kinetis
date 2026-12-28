<?php

declare(strict_types=1);

namespace Kinetis\McpTasks;

use Kinetis\Http\CurrentUserInterface;

/**
 * Restores the caller a task runs as. The application binds it: a task is
 * started by an authenticated caller over HTTP, and the queue worker that
 * runs the task has no request to authenticate, so it asks this for the
 * same user again, by the class and the id the starting request's
 * CurrentUserInterface had.
 *
 * Return null when that user no longer exists or may no longer act. The
 * task then fails without running any tool code: it never runs as
 * anonymous or as anyone else. Return a user of exactly $class whose id()
 * is exactly $id; anything else fails the task the same way.
 *
 * No token or credential is stored with a task, so this restores by
 * identity alone: look the user up by id, as a session restores one.
 */
interface TaskUserResolver
{
    public function resolve(string $class, string|int $id): ?CurrentUserInterface;
}
