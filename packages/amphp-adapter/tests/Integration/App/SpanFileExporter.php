<?php

declare(strict_types=1);

namespace Kinetis\AmphpAdapter\Tests\Integration\App;

use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Common\Future\CompletedFuture;
use OpenTelemetry\SDK\Common\Future\FutureInterface;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;

/** Appends each finished span to a file as one JSON line. */
final readonly class SpanFileExporter implements SpanExporterInterface
{
    public function __construct(
        private string $file,
    ) {}

    #[\Override]
    public function export(iterable $batch, ?CancellationInterface $cancellation = null): FutureInterface
    {
        foreach ($batch as $span) {
            if (!$span instanceof SpanDataInterface) {
                continue;
            }

            file_put_contents($this->file, json_encode([
                'name' => $span->getName(),
                'kind' => $span->getKind(),
                'trace' => $span->getTraceId(),
                'span' => $span->getSpanId(),
                'parent' => $span->getParentContext()->isValid() ? $span->getParentSpanId() : null,
                'attributes' => $span->getAttributes()->toArray(),
            ], JSON_THROW_ON_ERROR) . "\n", FILE_APPEND | LOCK_EX);
        }

        return new CompletedFuture(true);
    }

    #[\Override]
    public function shutdown(?CancellationInterface $cancellation = null): bool
    {
        return true;
    }

    #[\Override]
    public function forceFlush(?CancellationInterface $cancellation = null): bool
    {
        return true;
    }
}
