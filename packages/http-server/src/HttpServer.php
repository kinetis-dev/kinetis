<?php

declare(strict_types=1);

namespace Kinetis\HttpServer;

use Closure;
use InvalidArgumentException;
use Kinetis\Config\Config;
use Kinetis\Config\EnvFile;
use Kinetis\Http\Form\FormLimits;
use Kinetis\Http\TrustedProxies;
use Kinetis\ProcessSupervisor\DispatchChannel;
use Kinetis\ProcessSupervisor\ServerConfig;
use Kinetis\ProcessSupervisor\Supervisor;
use Kinetis\Runtime\HttpStartup;

use function Amp\File\createDefaultDriver;

/**
 * The program `bin/kinetis-serve` runs: read the server settings, bind
 * the listener, and hand it to a {@see Supervisor} whose every child
 * boots the application through {@see HttpStartup} and serves it with an
 * {@see HttpServerAdapter} over the connections the supervisor hands it.
 *
 * The parent reads `.env` and the environment, checks the static file
 * settings, binds the socket and loads the classmap's classes into
 * opcache; everything else (the application boot, the database pool
 * warm-up, the event loop, the filesystem driver) happens in each child
 * after the fork.
 */
final class HttpServer
{
    private function __construct() {}

    /**
     * Returns the process exit code once the supervisor has stopped, as
     * {@see Supervisor::run()} describes it, or 1 at once, after one line
     * on standard error, for a static file setting it refuses.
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

        try {
            $static = StaticFileSettings::fromConfig($environment, $projectRoot);
        } catch (InvalidArgumentException $e) {
            fwrite(\STDERR, $e->getMessage() . "\n");

            return 1;
        }

        // No worker-process pool stands in: without libeio every file read
        // would be an IPC round trip.
        if ($static !== null && !\extension_loaded('eio')) {
            fwrite(\STDERR, "APP_STATIC_ROOT needs ext-eio, which reads files without blocking the event loop; install it with `pie install osmanov/pecl-eio:^4.0.2`.\n");

            return 1;
        }

        $listener = Supervisor::listen($config);

        $supervisor = new Supervisor(
            $config->cores,
            $config->shutdownTimeout,
            static function (DispatchChannel $channel, Closure $ready) use ($projectRoot, $config, $maxBodyBytes, $static): int {
                // After the fork: the eio driver initialises libeio and
                // keeps its descriptor in process-wide state.
                $staticFiles = $static === null ? null : new StaticFiles($static, createDefaultDriver());

                HttpStartup::assemble(
                    $projectRoot,
                    static fn (TrustedProxies $trustedProxies): HttpServerAdapter => new HttpServerAdapter(
                        $trustedProxies,
                        $channel,
                        $config,
                        $maxBodyBytes,
                        $ready,
                        $staticFiles,
                    ),
                )->serve();

                return 0;
            },
            $config->opcacheWarmup,
        );

        return $supervisor->run($listener);
    }
}
