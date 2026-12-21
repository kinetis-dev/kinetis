<?php

declare(strict_types=1);

// AmphpAdapter in this one process over a listener without TCP_NODELAY,
// so Nagle's algorithm holds any second write of a response until the
// client ACKs the first. Every request is answered `hello`.

require __DIR__ . '/../../vendor/autoload.php';

use Kinetis\AmphpAdapter\AmphpAdapter;
use Kinetis\ProcessSupervisor\ServerConfig;
use Kinetis\AmphpAdapter\Tests\Support\InheritedServerSocketFactory;
use Kinetis\Config\Config;
use Kinetis\Http\TrustedProxies;
use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;

$config = ServerConfig::fromConfig(Config::fromEnvironment());
$listener = stream_socket_server($config->listenAddress(), $errno, $errstr)
    ?: throw new RuntimeException("Could not listen: {$errstr} ({$errno})");

(new AmphpAdapter(
    TrustedProxies::fromList([]),
    new InheritedServerSocketFactory($listener),
    (string) stream_socket_get_name($listener, false),
    $config,
    static function (): void {},
))->run(static fn (): ResponseInterface => new Response(200, ['Content-Type' => 'text/plain'], 'hello'));
