<?php

declare(strict_types=1);

namespace Kinetis\AmphpAdapter;

use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Stringable;

/**
 * The logger amphp's server is given: it passes on warning and above and
 * drops debug, info and notice records, which amphp writes for every
 * connection and request, so serving a request costs no log write.
 *
 * @internal
 */
final class WarningLogger extends AbstractLogger
{
    private const array DROPPED = [LogLevel::DEBUG => true, LogLevel::INFO => true, LogLevel::NOTICE => true];

    public function __construct(
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * @param array<array-key, mixed> $context
     */
    #[\Override]
    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        if (is_string($level) && isset(self::DROPPED[$level])) {
            return;
        }

        $this->logger->log($level, $message, $context);
    }
}
