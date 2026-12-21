<?php

declare(strict_types=1);

namespace Kinetis\ProcessSupervisor;

use InvalidArgumentException;
use Kinetis\Config\Config;
use Kinetis\Http\Form\FormLimits;

/**
 * What a supervised server runtime reads from the environment,
 * validated once in the supervisor before anything forks.
 *
 * - `APP_HOST` / `APP_PORT`: the address the one listening socket binds,
 *   `0.0.0.0:8080` by default.
 * - `APP_CORES`: the number of server processes, 1 by default.
 * - `APP_MAX_CONNECTIONS`: client connections one process holds open at
 *   once, 1000 by default. A connection past it waits in the listen
 *   backlog. A connection carries one request at a time, so this also
 *   bounds how many requests one process can have waiting for a pooled
 *   database connection.
 * - `APP_SHUTDOWN_TIMEOUT`: seconds a process waits for in-flight
 *   requests after `SIGTERM` before it closes its pools and exits,
 *   20 by default.
 * - `APP_KEEPALIVE_TIMEOUT`: seconds kinetis/http-server keeps an idle
 *   kept-alive connection open, 75 by default: longer than the 60
 *   seconds a load balancer commonly keeps its idle backend connections,
 *   so the load balancer, not the server, closes them.
 * - `APP_WRITE_TIMEOUT`: seconds kinetis/http-server lets a response's
 *   unsent bytes wait without the client taking any before it closes
 *   the connection, 30 by default. A response the client keeps reading
 *   has no deadline.
 * - `APP_OPCACHE_WARMUP`: whether the supervisor loads the classmap's
 *   classes into opcache before it forks ({@see OpcacheWarmup}), on by
 *   default.
 *
 * `$bodySizeLimit` is amphp's driver limit, twice `MAX_BODY_SIZE`: an
 * outer defence only, since `RequestBodyMiddleware` refuses a body past
 * `MAX_BODY_SIZE` first. kinetis/http-server reads `MAX_BODY_SIZE`
 * itself and does not use it.
 */
final readonly class ServerConfig
{
    public const string DEFAULT_HOST = '0.0.0.0';

    public const int DEFAULT_PORT = 8080;

    public const int DEFAULT_MAX_CONNECTIONS = 1000;

    public const float DEFAULT_SHUTDOWN_TIMEOUT = 20.0;

    public const float DEFAULT_KEEPALIVE_TIMEOUT = 75.0;

    public const float DEFAULT_WRITE_TIMEOUT = 30.0;

    public function __construct(
        public string $host = self::DEFAULT_HOST,
        public int $port = self::DEFAULT_PORT,
        public int $cores = 1,
        public int $maxConnections = self::DEFAULT_MAX_CONNECTIONS,
        public float $shutdownTimeout = self::DEFAULT_SHUTDOWN_TIMEOUT,
        public int $bodySizeLimit = 2 * FormLimits::DEFAULT_MAX_BODY_BYTES,
        public bool $opcacheWarmup = true,
        public float $keepAliveTimeout = self::DEFAULT_KEEPALIVE_TIMEOUT,
        public float $writeTimeout = self::DEFAULT_WRITE_TIMEOUT,
    ) {
        if ($host === '') {
            throw new InvalidArgumentException('APP_HOST must not be empty.');
        }

        if ($port < 0 || $port > 65_535) {
            throw new InvalidArgumentException("APP_PORT must be between 0 and 65535, got {$port}.");
        }

        if ($cores < 1) {
            throw new InvalidArgumentException("APP_CORES must be at least 1, got {$cores}.");
        }

        if ($maxConnections < 1) {
            throw new InvalidArgumentException("APP_MAX_CONNECTIONS must be at least 1, got {$maxConnections}.");
        }

        if ($shutdownTimeout <= 0) {
            throw new InvalidArgumentException("APP_SHUTDOWN_TIMEOUT must be a positive number of seconds, got {$shutdownTimeout}.");
        }

        if ($keepAliveTimeout <= 0) {
            throw new InvalidArgumentException("APP_KEEPALIVE_TIMEOUT must be a positive number of seconds, got {$keepAliveTimeout}.");
        }

        if ($writeTimeout <= 0) {
            throw new InvalidArgumentException("APP_WRITE_TIMEOUT must be a positive number of seconds, got {$writeTimeout}.");
        }

        if ($bodySizeLimit < 1) {
            throw new InvalidArgumentException("The driver body limit must be positive, got {$bodySizeLimit}.");
        }
    }

    public static function fromConfig(Config $config): self
    {
        return new self(
            host: $config->string('APP_HOST', self::DEFAULT_HOST),
            port: $config->int('APP_PORT', self::DEFAULT_PORT),
            cores: $config->int('APP_CORES', 1),
            maxConnections: $config->int('APP_MAX_CONNECTIONS', self::DEFAULT_MAX_CONNECTIONS),
            shutdownTimeout: $config->float('APP_SHUTDOWN_TIMEOUT', self::DEFAULT_SHUTDOWN_TIMEOUT),
            // Doubled for amphp: at MAX_BODY_SIZE its driver refuses a chunked
            // body past it before RequestBodyMiddleware gives the Kinetis 413.
            bodySizeLimit: 2 * FormLimits::fromConfig($config)->maxBodyBytes,
            opcacheWarmup: $config->bool('APP_OPCACHE_WARMUP', true),
            keepAliveTimeout: $config->float('APP_KEEPALIVE_TIMEOUT', self::DEFAULT_KEEPALIVE_TIMEOUT),
            writeTimeout: $config->float('APP_WRITE_TIMEOUT', self::DEFAULT_WRITE_TIMEOUT),
        );
    }

    /** The address `stream_socket_server()` binds. */
    public function listenAddress(): string
    {
        $host = str_contains($this->host, ':') ? "[{$this->host}]" : $this->host;

        return "tcp://{$host}:{$this->port}";
    }
}
