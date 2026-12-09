<?php

declare(strict_types=1);

namespace Kinetis\AmphpAdapter\Tests;

use Kinetis\AmphpAdapter\WarningLogger;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;
use Stringable;

final class WarningLoggerTest extends TestCase
{
    public function test_it_drops_records_below_warning_and_passes_the_rest_on(): void
    {
        $inner = new class extends AbstractLogger {
            /** @var list<array{mixed, string, array<array-key, mixed>}> */
            public array $records = [];

            /** @param array<array-key, mixed> $context */
            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = [$level, (string) $message, $context];
            }
        };
        $logger = new WarningLogger($inner);

        $logger->debug('accepted');
        $logger->info('stopping');
        $logger->notice('notice');
        $logger->warning('slow client', ['peer' => '203.0.113.9']);
        $logger->error('failed');
        $logger->critical('critical');
        $logger->alert('alert');
        $logger->emergency('emergency');

        self::assertSame([
            [LogLevel::WARNING, 'slow client', ['peer' => '203.0.113.9']],
            [LogLevel::ERROR, 'failed', []],
            [LogLevel::CRITICAL, 'critical', []],
            [LogLevel::ALERT, 'alert', []],
            [LogLevel::EMERGENCY, 'emergency', []],
        ], $inner->records);
    }
}
