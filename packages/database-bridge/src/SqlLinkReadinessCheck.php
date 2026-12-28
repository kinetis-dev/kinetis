<?php

declare(strict_types=1);

namespace Kinetis\DatabaseBridge;

use Kinetis\Container\AppScope;
use Kinetis\Http\Readiness\ReadinessCheck;
use Kinetis\Persistence\Contract\SqlLink;
use LogicException;

/**
 * Runs `SELECT 1` on the root link bound as $binding, resolved from the
 * application scope each time the check runs, so an application's
 * replacement of the binding is the link checked. No ORM and no
 * transaction: the query borrows a pooled connection like any other
 * statement on the link and returns it.
 */
final readonly class SqlLinkReadinessCheck implements ReadinessCheck
{
    public function __construct(
        private AppScope $app,
        private string $binding,
    ) {}

    #[\Override]
    public function name(): string
    {
        return $this->binding;
    }

    #[\Override]
    public function check(): void
    {
        $link = $this->app->get($this->binding);

        if (!$link instanceof SqlLink) {
            throw new LogicException("\"{$this->binding}\" is bound to " . get_debug_type($link) . ', not a SqlLink.');
        }

        $link->query('SELECT 1');
    }
}
