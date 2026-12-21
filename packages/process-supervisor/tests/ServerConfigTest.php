<?php

declare(strict_types=1);

namespace Kinetis\ProcessSupervisor\Tests;

use InvalidArgumentException;
use Kinetis\ProcessSupervisor\ServerConfig;
use Kinetis\Config\Config;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ServerConfigTest extends TestCase
{
    public function test_the_defaults(): void
    {
        $config = ServerConfig::fromConfig(new Config([]));

        self::assertSame('tcp://0.0.0.0:8080', $config->listenAddress());
        self::assertSame(1, $config->cores);
        self::assertSame(1000, $config->maxConnections);
        self::assertSame(20.0, $config->shutdownTimeout);
        self::assertSame(2 * 2_097_152, $config->bodySizeLimit);
        self::assertTrue($config->opcacheWarmup);
        self::assertSame(75.0, $config->keepAliveTimeout);
        self::assertSame(30.0, $config->writeTimeout);
    }

    public function test_the_keys_and_the_driver_body_limit_follow_the_environment(): void
    {
        $config = ServerConfig::fromConfig(new Config([
            'APP_HOST' => '::1',
            'APP_PORT' => '9000',
            'APP_CORES' => '4',
            'APP_MAX_CONNECTIONS' => '250',
            'APP_SHUTDOWN_TIMEOUT' => '2.5',
            'MAX_BODY_SIZE' => '1000',
            'APP_OPCACHE_WARMUP' => 'false',
            'APP_KEEPALIVE_TIMEOUT' => '350',
            'APP_WRITE_TIMEOUT' => '4.5',
        ]));

        self::assertSame('tcp://[::1]:9000', $config->listenAddress());
        self::assertSame(4, $config->cores);
        self::assertSame(250, $config->maxConnections);
        self::assertSame(2.5, $config->shutdownTimeout);
        self::assertSame(2000, $config->bodySizeLimit);
        self::assertFalse($config->opcacheWarmup);
        self::assertSame(350.0, $config->keepAliveTimeout);
        self::assertSame(4.5, $config->writeTimeout);
    }

    /**
     * @param array<string, string> $values
     */
    #[DataProvider('invalid')]
    public function test_an_unusable_value_is_refused(array $values, string $key): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($key);

        ServerConfig::fromConfig(new Config($values));
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function invalid(): iterable
    {
        yield 'no cores' => [['APP_CORES' => '0'], 'APP_CORES'];
        yield 'no connections' => [['APP_MAX_CONNECTIONS' => '0'], 'APP_MAX_CONNECTIONS'];
        yield 'no shutdown time' => [['APP_SHUTDOWN_TIMEOUT' => '0'], 'APP_SHUTDOWN_TIMEOUT'];
        yield 'no keep-alive time' => [['APP_KEEPALIVE_TIMEOUT' => '0'], 'APP_KEEPALIVE_TIMEOUT'];
        yield 'no write time' => [['APP_WRITE_TIMEOUT' => '0'], 'APP_WRITE_TIMEOUT'];
        yield 'port out of range' => [['APP_PORT' => '70000'], 'APP_PORT'];
    }
}
