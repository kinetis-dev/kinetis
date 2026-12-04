<?php

declare(strict_types=1);

namespace Kinetis\Tests\Console\Fixtures\InspectProject;

use Kinetis\Http\Attributes\AsMiddlewareGroup;
use Kinetis\Tests\Http\Fixtures\RecordingMiddleware;

#[AsMiddlewareGroup('audited')]
final class AuditMiddleware extends RecordingMiddleware {}
