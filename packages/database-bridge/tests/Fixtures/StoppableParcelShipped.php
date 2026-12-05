<?php

declare(strict_types=1);

namespace Kinetis\DatabaseBridge\Tests\Fixtures;

use Psr\EventDispatcher\StoppableEventInterface;

final class StoppableParcelShipped implements StoppableEventInterface
{
    public function isPropagationStopped(): bool
    {
        return false;
    }
}
