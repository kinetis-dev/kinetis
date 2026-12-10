<?php

declare(strict_types=1);

namespace Kinetis\Runtime\Adapters;

use Kinetis\Http\TrustedProxies;
use Kinetis\Runtime\ClientConnectionInterface;
use Kinetis\Runtime\RuntimeAdapterInterface;
use Kinetis\Runtime\SuperglobalsBridge;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Revolt\EventLoop;
use Throwable;

/**
 * The classic "boot and die" driver: one request, from superglobals, per
 * script execution: FPM reuses the worker process, but re-enters the
 * script for every request it serves. Not Kinetis's optimization target,
 * but the Kernel doesn't care; this adapter exists so the same
 * application code runs unmodified under PHP-FPM/CGI while a persistent
 * runtime isn't available or isn't wanted.
 */
final class FpmAdapter implements RuntimeAdapterInterface
{
    public function __construct(
        private readonly TrustedProxies $trustedProxies,
    ) {}

    /**
     * @param callable(ServerRequestInterface, ClientConnectionInterface): ResponseInterface $handler
     */
    #[\Override]
    public function run(callable $handler): void
    {
        SuperglobalsBridge::handle($handler, $this->trustedProxies);

        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }

        self::settleRequest();
    }

    /**
     * Runs what the loop already holds for the finished request, such as
     * the release of a streamed response's request scope that nothing
     * settled, before the script ends, and never waits for an empty loop.
     */
    private static function settleRequest(): void
    {
        try {
            $suspension = EventLoop::getSuspension();
            EventLoop::defer($suspension->resume(...));
            $suspension->suspend();
        } catch (Throwable $e) {
            error_log(sprintf(
                'Event loop work left by the finished request failed: %s: %s in %s:%d',
                $e::class,
                $e->getMessage(),
                $e->getFile(),
                $e->getLine(),
            ));
        }
    }

    #[\Override]
    public function collectsCyclesAfterRequest(): bool
    {
        return false;
    }
}
