<?php

declare(strict_types=1);

namespace Kinetis\Passkeys\Tests\Fixtures;

use Psr\Log\AbstractLogger;
use Stringable;

final class RecordingLogger extends AbstractLogger
{
    /** @var list<array{level: mixed, message: string, context: array<array-key, mixed>}> */
    public array $records = [];

    /**
     * @param array<array-key, mixed> $context
     */
    #[\Override]
    public function log($level, string|Stringable $message, array $context = []): void
    {
        $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
    }

    /** @return list<string> */
    public function reasons(): array
    {
        return \array_values(\array_map(static fn (array $record): string => (string) ($record['context']['reason'] ?? ''), $this->records));
    }
}
