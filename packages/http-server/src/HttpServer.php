<?php

declare(strict_types=1);

namespace Kinetis\HttpServer;

use Closure;
use Kinetis\Config\Config;
use Kinetis\Config\EnvFile;
use Kinetis\Http\Form\FormLimits;
use Kinetis\Http\TrustedProxies;
use Kinetis\ProcessSupervisor\DispatchChannel;
use Kinetis\ProcessSupervisor\ServerConfig;
use Kinetis\ProcessSupervisor\Supervisor;
use Kinetis\Runtime\HttpStartup;

/**
 * The program `bin/kinetis-serve` runs: read the server settings, bind
 * the listener, and hand it to a {@see Supervisor} whose every child
 * boots the application through {@see HttpStartup} and serves it with an
 * {@see HttpServerAdapter} over the connections the supervisor hands it.
 *
 * The parent reads `.env` and the environment, binds the socket and
 * loads the classmap's classes into opcache; everything else (the
 * application boot, the database pool warm-up, the event loop) happens
 * in each child after the fork.
 */
final class HttpServer
{
    private function __construct() {}

    /**
     * Returns the process exit code once the supervisor has stopped, as
     * {@see Supervisor::run()} describes it.
     * `KINETIS_RUNTIME=resident-event-loop` must already be in the
     * environment, so the database layer chooses the native driver and
     * warms the whole pool when each child boots.
     */
    public static function run(string $projectRoot): int
    {
        EnvFile::safeLoad($projectRoot);

        $environment = Config::fromEnvironment();
        $config = ServerConfig::fromConfig($environment);
        $maxBodyBytes = FormLimits::fromConfig($environment)->maxBodyBytes;
        $listener = Supervisor::listen($config);

        $supervisor = new Supervisor(
            $config->cores,
            $config->shutdownTimeout,
            static function (DispatchChannel $channel, Closure $ready) use ($projectRoot, $config, $maxBodyBytes): int {
                HttpStartup::assemble(
                    $projectRoot,
                    static fn (TrustedProxies $trustedProxies): HttpServerAdapter => new HttpServerAdapter(
                        $trustedProxies,
                        $channel,
                        $config,
                        $maxBodyBytes,
                        $ready,
                    ),
                )->serve();

                return 0;
            },
            $config->opcacheWarmup,
        );

        return $supervisor->run($listener);
    }
}
