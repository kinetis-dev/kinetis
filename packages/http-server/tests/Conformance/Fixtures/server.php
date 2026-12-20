<?php

declare(strict_types=1);

// The server HttpServerDriver starts: the supervisor and one child running
// HttpServerAdapter over the shared conformance handler that the framework's
// and RoadRunner's fixtures use (an X-Conformance-Id/X-Conformance-Response
// header pair, an observed-request JSON file under
// KINETIS_CONFORMANCE_STATE_DIR), behind the one middleware the body
// contract lives in.

require __DIR__ . '/../../../vendor/autoload.php';

use Kinetis\HttpServer\HttpServerAdapter;
use Kinetis\ProcessSupervisor\DispatchChannel;
use Kinetis\ProcessSupervisor\ServerConfig;
use Kinetis\ProcessSupervisor\Supervisor;
use Kinetis\Config\Config;
use Kinetis\Http\CallableRequestHandler;
use Kinetis\Http\Form\FormLimits;
use Kinetis\Http\Middleware\RequestBodyMiddleware;
use Kinetis\Http\MiddlewarePipeline;
use Kinetis\Http\TrustedProxies;
use Kinetis\Testing\Runtime\ObservedRequest;
use Kinetis\Testing\Runtime\ResponseSpec;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

$config = Config::fromEnvironment();
$server = ServerConfig::fromConfig($config);
$listener = Supervisor::listen($server);

exit((new Supervisor(1, $server->shutdownTimeout, static function (DispatchChannel $channel, Closure $ready) use ($config, $server): int {
    $pipeline = new MiddlewarePipeline(
        [new RequestBodyMiddleware(FormLimits::fromConfig($config))],
        new CallableRequestHandler(static function (ServerRequestInterface $request): ResponseInterface {
            if ($request->getUri()->getPath() === '/__conformance/throw') {
                throw new RuntimeException('SENSITIVE_INTERNAL_DETAIL');
            }

            $stateDir = getenv('KINETIS_CONFORMANCE_STATE_DIR');
            $id = $request->getHeaderLine('X-Conformance-Id');

            if (!is_string($stateDir) || $stateDir === '' || preg_match('/^[0-9a-f]{32}$/', $id) !== 1) {
                throw new LogicException('conformance server invoked without its state directory or dispatch id');
            }

            file_put_contents(
                $stateDir . '/' . $id . '.json',
                json_encode(ObservedRequest::fromServerRequest($request)->toArray(), JSON_THROW_ON_ERROR),
            );

            /** @var array<string, mixed> $spec */
            $spec = json_decode(
                (string) base64_decode($request->getHeaderLine('X-Conformance-Response'), strict: true),
                true,
                flags: JSON_THROW_ON_ERROR,
            );

            return ResponseSpec::fromArray($spec)->toResponse()
                ->withHeader('X-Conformance-Worker-Pid', (string) getmypid());
        }),
    );

    (new HttpServerAdapter(TrustedProxies::fromConfig($config), $channel, $server, FormLimits::fromConfig($config)->maxBodyBytes, $ready))
        ->run($pipeline->handle(...));

    return 0;
}))->run($listener));
