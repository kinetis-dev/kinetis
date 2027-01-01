<?php

declare(strict_types=1);

namespace Kinetis\DatabaseBridge;

use Kinetis\Http\Readiness\ReadinessCheck;

/**
 * Runs `SELECT 1` on one read replica, registered only for a connection
 * whose DB_READ_FALLBACK is `fail`, where a down replica fails its reads.
 * A replica inside its cooldown fails without being reached; see
 * {@see ReadReplicas::check()}.
 */
final readonly class ReadReplicaReadinessCheck implements ReadinessCheck
{
    public function __construct(
        private ReadReplicas $replicas,
        private int $index,
        private string $name,
    ) {}

    #[\Override]
    public function name(): string
    {
        return $this->name;
    }

    #[\Override]
    public function check(): void
    {
        $this->replicas->check($this->index);
    }
}
