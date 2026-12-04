<?php

declare(strict_types=1);

namespace Kinetis\Tests\Console\Fixtures\InspectProject;

use Kinetis\Http\Attributes\AsGlobalMiddleware;
use Kinetis\Tests\Http\Fixtures\RecordingMiddleware;

#[AsGlobalMiddleware]
final class RequestIdMiddleware extends RecordingMiddleware {}
