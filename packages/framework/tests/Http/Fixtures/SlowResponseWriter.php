<?php

declare(strict_types=1);

namespace Kinetis\Tests\Http\Fixtures;

use Kinetis\Runtime\ResponseWriter;
use Revolt\EventLoop;

/**
 * A writer under backpressure: each write is taken whole, in call
 * order, and the writing Fiber is then held for $delay seconds, the way
 * a writer waiting for a slow client holds it. Anything else that writes
 * meanwhile lands between two writes, never inside one.
 */
final class SlowResponseWriter implements ResponseWriter
{
    /** @var list<string> */
    public array $frames = [];

    public function __construct(
        private readonly float $delay,
    ) {}

    #[\Override]
    public function write(string $bytes): void
    {
        $this->frames[] = $bytes;

        $resume = EventLoop::getSuspension();
        EventLoop::delay($this->delay, static fn () => $resume->resume());
        $resume->suspend();
    }
}
