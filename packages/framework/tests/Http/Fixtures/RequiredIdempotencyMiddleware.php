<?php

declare(strict_types=1);

namespace Kinetis\Tests\Http\Fixtures;

use Kinetis\Http\Middleware\IdempotencyMiddleware;

/**
 * The documented policy shape: a thin subclass reached through
 * #[Middleware(...)] with no constructor of its own.
 */
final class RequiredIdempotencyMiddleware extends IdempotencyMiddleware
{
    #[\Override]
    protected function required(): bool
    {
        return true;
    }
}
