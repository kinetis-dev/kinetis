<?php

declare(strict_types=1);

namespace Kinetis\AmphpAdapter;

use Closure;
use Kinetis\Config\Config;
use Kinetis\Config\EnvFile;
use Kinetis\Http\TrustedProxies;
use Kinetis\ProcessSupervisor\DispatchChannel;
use Kinetis\ProcessSupervisor\ServerConfig;
use Kinetis\ProcessSupervisor\Supervisor;
use Kinetis\Runtime\HttpStartup;

/**
 * The amphp runtime's program, which `bin/kinetis-amphp` runs: read the
 * server settings, bind the listener, and hand it to a
 * {@see Supervisor} whose every child boots the application through
 * {@see HttpStartup} and serves it with an {@see AmphpAdapter} over the
 * connections the supervisor hands it.
 *
 * The parent reads `.env` and the environment, binds the socket and
 * loads the classmap's classes into opcache; everything else (the
 * application boot, the database pool warm-up, the event loop) happens
 * in each child after the fork.
 */
final class AmphpServer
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

        $config = ServerConfig::fromConfig(Config::fromEnvironment());
        $listener = Supervisor::listen($config);
        $address = (string) stream_socket_get_name($listener, false);

        $supervisor = new Supervisor(
            $config->cores,
            $config->shutdownTimeout,
            static function (DispatchChannel $channel, Closure $ready) use ($projectRoot, $config, $address): int {
                HttpStartup::assemble(
                    $projectRoot,
                    static fn (TrustedProxies $trustedProxies): AmphpAdapter => new AmphpAdapter(
                        $trustedProxies,
                        new DispatchedServerSocketFactory($channel),
                        $address,
                        $config,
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
