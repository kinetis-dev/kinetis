<?php

declare(strict_types=1);

namespace Kinetis\Session;

use Kinetis\Http\CurrentUserInterface;

/**
 * Resolves the user a session is signed in as. The application binds
 * one; {@see Middleware\SessionAuthMiddleware} calls it on every
 * request it guards.
 */
interface SessionUserProviderInterface
{
    /**
     * The user, or null when the id no longer names one (deleted or
     * disabled), which signs the session out.
     */
    public function findById(string|int $id): ?CurrentUserInterface;
}
