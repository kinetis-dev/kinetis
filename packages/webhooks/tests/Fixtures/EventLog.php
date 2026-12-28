<?php

declare(strict_types=1);

namespace Kinetis\Webhooks\Tests\Fixtures;

final class EventLog
{
    /** @var list<object> */
    public array $events = [];

    public bool $throw = false;
}
