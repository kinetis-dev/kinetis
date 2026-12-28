<?php

declare(strict_types=1);

namespace Kinetis\Http\Readiness;

/**
 * One dependency `GET /__kinetis/ready` verifies, added to
 * {@see ReadinessChecks} from a package bootstrap or `bootstrap.php`.
 *
 * check() returns when the dependency answers and throws when it does
 * not. It waits through Revolt rather than blocking, and it may outlive
 * the probe that started it: one that misses the deadline is abandoned,
 * not cancelled, and finishes on its own. It therefore resolves what it
 * needs from the application scope when it runs and never touches a
 * RequestScope, an EntityManager or a TransactionGuard.
 */
interface ReadinessCheck
{
    /**
     * The name a failing check is reported under, unique within the
     * registry.
     */
    public function name(): string;

    public function check(): void;
}
