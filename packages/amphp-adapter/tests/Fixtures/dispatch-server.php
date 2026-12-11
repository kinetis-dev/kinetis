<?php

declare(strict_types=1);

// The supervisor over APP_CORES server processes with no application:
// every response names the process that served it in X-Pid, `/slow`
// answers after one second, and each process logs `ready <pid>` once it
// serves, after its accept loop has asked for its first connection.

require __DIR__ . '/../../vendor/autoload.php';

use Kinetis\AmphpAdapter\AmphpAdapter;
use Kinetis\AmphpAdapter\DispatchedServerSocketFactory;
use Kinetis\AmphpAdapter\ServerConfig;
use Kinetis\AmphpAdapter\Supervisor;
use Kinetis\Config\Config;
use Kinetis\Http\TrustedProxies;
use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Revolt\EventLoop;

use function Amp\delay;

$config = ServerConfig::fromConfig(Config::fromEnvironment());
$listener = Supervisor::listen($config);
$address = (string) stream_socket_get_name($listener, false);

exit((new Supervisor($config->cores, $config->shutdownTimeout, static function (DispatchedServerSocketFactory $sockets, Closure $ready) use ($config, $address): int {
    $announce = static function () use ($ready): void {
        $ready();
        EventLoop::queue(static fn () => error_log('ready ' . getmypid()));
    };

    (new AmphpAdapter(TrustedProxies::fromList([]), $sockets, $address, $config, $announce))
        ->run(static function (ServerRequestInterface $request): ResponseInterface {
            if ($request->getUri()->getPath() === '/slow') {
                delay(1.0);
            }

            return new Response(200, ['X-Pid' => (string) getmypid()], 'ok');
        });

    return 0;
}))->run($listener));
