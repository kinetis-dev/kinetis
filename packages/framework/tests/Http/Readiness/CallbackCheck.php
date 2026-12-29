<?php

declare(strict_types=1);

namespace Kinetis\Tests\Http\Readiness;

use Closure;
use Kinetis\Http\Readiness\ReadinessCheck;

/**
 * A readiness check whose body is the test's closure, counting how often
 * it was started.
 */
final class CallbackCheck implements ReadinessCheck
{
    public int $starts = 0;

    /**
     * @param Closure(): void $body
     */
    public function __construct(
        private readonly string $name,
        private readonly Closure $body,
    ) {}

    #[\Override]
    public function name(): string
    {
        return $this->name;
    }

    #[\Override]
    public function check(): void
    {
        ++$this->starts;
        ($this->body)();
    }
}
