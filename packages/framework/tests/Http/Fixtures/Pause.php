<?php

declare(strict_types=1);

namespace Kinetis\Tests\Http\Fixtures;

/**
 * A marker a request scope's factory returns, suspending the current
 * Fiber first when it runs inside one.
 */
final readonly class Pause {}
