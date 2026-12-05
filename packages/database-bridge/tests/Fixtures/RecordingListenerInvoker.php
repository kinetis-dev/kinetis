<?php

declare(strict_types=1);

namespace Kinetis\DatabaseBridge\Tests\Fixtures;

use Kinetis\Container\RequestScope;
use Kinetis\Events\ListenerInvokerInterface;

/** Stands in for a queue push: records the invocation instead of running it. */
final readonly class RecordingListenerInvoker implements ListenerInvokerInterface
{
    public function __construct(private ParcelLog $log) {}

    public function invoke(string $listenerClass, string $method, object $event, RequestScope $scope): void
    {
        $this->log->entries[] = "pushed:{$listenerClass}::{$method}";
    }
}
