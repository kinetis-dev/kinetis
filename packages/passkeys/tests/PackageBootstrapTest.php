<?php

declare(strict_types=1);

namespace Kinetis\Passkeys\Tests;

use InvalidArgumentException;
use Kinetis\Config\Config;
use Kinetis\Config\Exception\InvalidConfigValueException;
use Kinetis\Container\AppScope;
use Kinetis\Passkeys\PackageBootstrap;
use Kinetis\Passkeys\PasskeyCeremonies;
use Kinetis\Passkeys\PasskeySettings;
use Kinetis\Passkeys\PasskeyStoreInterface;
use Kinetis\Passkeys\Store\SqlPasskeyStore;
use Kinetis\Passkeys\Tests\Fixtures\InMemoryPasskeyStore;
use Kinetis\Persistence\Contract\SqlLink;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PackageBootstrapTest extends TestCase
{
    public function test_nothing_is_bound_without_an_rp_id(): void
    {
        $app = new AppScope();
        new PackageBootstrap()->register($app, new Config(['PASSKEY_ORIGINS' => 'https://example.com']));

        self::assertFalse($app->has(PasskeySettings::class));
        self::assertFalse($app->has(PasskeyStoreInterface::class));
        self::assertFalse($app->has(PasskeyCeremonies::class));
    }

    public function test_settings_store_and_one_ceremonies_service_are_bound(): void
    {
        $app = new AppScope();
        $app->instance('db.auth', self::createStub(SqlLink::class));
        new PackageBootstrap()->register($app, new Config([
            'PASSKEY_RP_ID' => 'example.com',
            'PASSKEY_RP_NAME' => 'Example',
            'PASSKEY_ORIGINS' => ' https://example.com , https://app.example.com:8443 ',
            'PASSKEY_CHALLENGE_TTL' => '120',
            'PASSKEY_DB_CONNECTION' => 'auth',
        ]));
        $app->boot();

        $settings = $app->get(PasskeySettings::class);
        self::assertInstanceOf(PasskeySettings::class, $settings);
        self::assertSame('example.com', $settings->rpId);
        self::assertSame('Example', $settings->rpName);
        self::assertSame(['https://example.com', 'https://app.example.com:8443'], $settings->origins);
        self::assertSame(120, $settings->challengeTtl);
        self::assertInstanceOf(SqlPasskeyStore::class, $app->get(PasskeyStoreInterface::class));

        $ceremonies = $app->get(PasskeyCeremonies::class);
        self::assertInstanceOf(PasskeyCeremonies::class, $ceremonies);
        self::assertSame($ceremonies, $app->createRequestScope()->get(PasskeyCeremonies::class));
    }

    public function test_the_application_may_bind_its_own_store(): void
    {
        $app = new AppScope();
        new PackageBootstrap()->register($app, new Config(['PASSKEY_RP_ID' => 'example.com', 'PASSKEY_ORIGINS' => 'https://example.com']));
        $store = new InMemoryPasskeyStore();
        $app->instance(PasskeyStoreInterface::class, $store);
        $app->boot();

        self::assertSame($store, $app->get(PasskeyStoreInterface::class));
        self::assertInstanceOf(PasskeyCeremonies::class, $app->get(PasskeyCeremonies::class));
    }

    public function test_a_named_connection_nothing_binds_fails_at_boot(): void
    {
        $app = new AppScope();
        new PackageBootstrap()->register($app, new Config([
            'PASSKEY_RP_ID' => 'example.com',
            'PASSKEY_ORIGINS' => 'https://example.com',
            'PASSKEY_DB_CONNECTION' => 'auth',
        ]));

        $this->expectExceptionMessage('PASSKEY_DB_CONNECTION is "auth", and nothing is bound as "db.auth"; set DB_AUTH_CONNECTION');

        $app->boot();
    }

    public function test_the_rp_name_defaults_to_the_rp_id(): void
    {
        self::assertSame('localhost', new PasskeySettings('localhost', ['http://localhost:8000'])->rpName);
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function invalidConfigurations(): iterable
    {
        $base = ['PASSKEY_RP_ID' => 'example.com', 'PASSKEY_ORIGINS' => 'https://example.com'];

        yield 'RP ID with a scheme' => [['PASSKEY_RP_ID' => 'https://example.com'] + $base, 'PASSKEY_RP_ID must be a lowercase host name'];
        yield 'RP ID with a port' => [['PASSKEY_RP_ID' => 'example.com:443'] + $base, 'PASSKEY_RP_ID must be a lowercase host name'];
        yield 'uppercase RP ID' => [['PASSKEY_RP_ID' => 'Example.com'] + $base, 'PASSKEY_RP_ID must be a lowercase host name'];
        yield 'no origins' => [['PASSKEY_ORIGINS' => ' , '] + $base, 'PASSKEY_ORIGINS must list at least one origin'];
        yield 'origin with a path' => [['PASSKEY_ORIGINS' => 'https://example.com/'] + $base, 'is not an exact origin'];
        yield 'origin with a port too high' => [['PASSKEY_ORIGINS' => 'https://example.com:70000'] + $base, 'is not an exact origin'];
        yield 'origin on another site' => [['PASSKEY_ORIGINS' => 'https://example.org'] + $base, 'is not on PASSKEY_RP_ID "example.com"'];
        yield 'origin on a lookalike suffix' => [['PASSKEY_ORIGINS' => 'https://badexample.com'] + $base, 'is not on PASSKEY_RP_ID "example.com"'];
        yield 'http origin for a real domain' => [['PASSKEY_ORIGINS' => 'http://example.com'] + $base, 'must be https'];
        yield 'http on a subdomain of localhost' => [
            ['PASSKEY_RP_ID' => 'localhost', 'PASSKEY_ORIGINS' => 'http://app.localhost:8000'],
            'must be https',
        ];
        yield 'zero TTL' => [['PASSKEY_CHALLENGE_TTL' => '0'] + $base, 'PASSKEY_CHALLENGE_TTL must be a positive number of seconds, got 0.'];
    }

    /**
     * @param array<string, string> $values
     */
    #[DataProvider('invalidConfigurations')]
    public function test_an_unusable_configuration_fails_at_registration(array $values, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        new PackageBootstrap()->register(new AppScope(), new Config($values));
    }

    public function test_a_non_integer_ttl_names_the_variable(): void
    {
        $this->expectException(InvalidConfigValueException::class);
        $this->expectExceptionMessage('PASSKEY_CHALLENGE_TTL');

        PasskeySettings::fromConfig(new Config(['PASSKEY_RP_ID' => 'example.com', 'PASSKEY_ORIGINS' => 'https://example.com', 'PASSKEY_CHALLENGE_TTL' => '5m']));
    }

    public function test_http_localhost_is_accepted_for_the_localhost_rp_id(): void
    {
        $settings = PasskeySettings::fromConfig(new Config(['PASSKEY_RP_ID' => 'localhost', 'PASSKEY_ORIGINS' => 'http://localhost:8000,https://localhost']));

        self::assertNotNull($settings);
        self::assertSame(['http://localhost:8000', 'https://localhost'], $settings->origins);
    }
}
