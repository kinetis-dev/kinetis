<?php

declare(strict_types=1);

namespace Kinetis\Http\Readiness;

use Kinetis\Http\Attributes\Get;
use Kinetis\Http\Attributes\Hidden;
use Kinetis\Http\Responses\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;

/**
 * `GET /__kinetis/ready`: 200 when every registered check passes, 503
 * naming the failed ones otherwise. A discovered controller under
 * Kinetis\Http, like the OpenAPI routes, so it is served on every
 * adapter; `#[Hidden]` keeps it out of the OpenAPI document. See
 * https://kinetis.dev/docs/runtime-adapters.html#liveness-and-readiness.
 */
#[Hidden]
final readonly class ReadinessController
{
    public function __construct(
        private ReadinessChecks $checks,
        private LoggerInterface $logger,
    ) {}

    #[Get('/__kinetis/ready')]
    public function ready(): ResponseInterface
    {
        $failed = $this->checks->probe($this->logger);
        $headers = ['Cache-Control' => 'no-store'];

        if ($failed === []) {
            return JsonResponse::create(['status' => 'ready'], 200, $headers);
        }

        return JsonResponse::create(['status' => 'unready', 'failed' => $failed], 503, $headers);
    }
}
