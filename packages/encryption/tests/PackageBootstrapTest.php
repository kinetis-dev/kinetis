<?php

declare(strict_types=1);

namespace Kinetis\Encryption\Tests;

use InvalidArgumentException;
use Kinetis\Config\Config;
use Kinetis\Container\AppScope;
use Kinetis\Encryption\Encrypter;
use Kinetis\Encryption\PackageBootstrap;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PackageBootstrapTest extends TestCase
{
    public function test_nothing_is_bound_without_a_key(): void
    {
        $app = new AppScope();
        new PackageBootstrap()->register($app, new Config(['ENCRYPTION_KEY' => '']));

        self::assertFalse($app->has(Encrypter::class));
    }

    public function test_one_encrypter_is_bound_for_the_process_when_a_key_is_set(): void
    {
        $app = new AppScope();
        new PackageBootstrap()->register($app, new Config(['ENCRYPTION_KEY' => self::encoded('current')]));
        $app->boot();

        $encrypter = $app->get(Encrypter::class);
        self::assertInstanceOf(Encrypter::class, $encrypter);
        self::assertSame($encrypter, $app->createRequestScope()->get(Encrypter::class));
        self::assertSame('x', new Encrypter(self::raw('current'))->decrypt($encrypter->encrypt('x', 'test'), 'test'));
    }

    public function test_previous_keys_decrypt_in_the_bound_encrypter(): void
    {
        $app = new AppScope();
        new PackageBootstrap()->register($app, new Config([
            'ENCRYPTION_KEY' => self::encoded('current'),
            'ENCRYPTION_PREVIOUS_KEYS' => ' ' . self::encoded('older') . ' , ' . self::encoded('old') . ' ',
        ]));
        $app->boot();

        $encrypter = $app->get(Encrypter::class);
        self::assertInstanceOf(Encrypter::class, $encrypter);

        foreach (['older', 'old'] as $seed) {
            $value = new Encrypter(self::raw($seed))->encrypt('x', 'test');
            self::assertSame('x', $encrypter->decrypt($value, 'test'), $seed);
        }
    }

    /**
     * @return iterable<string, array{array<string, string>, string, string}>
     */
    public static function invalidConfigurations(): iterable
    {
        $valid = self::encoded('current');
        $short = sodium_bin2base64(str_repeat("\x01", 31), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        $long = sodium_bin2base64(str_repeat("\x01", 33), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        $padded = sodium_bin2base64(self::raw('padded'), SODIUM_BASE64_VARIANT_URLSAFE);
        $standard = sodium_bin2base64(self::rawWithStandardOnlyCharacters(), SODIUM_BASE64_VARIANT_ORIGINAL_NO_PADDING);

        yield 'current key too short' => [['ENCRYPTION_KEY' => $short], 'ENCRYPTION_KEY must encode exactly 32 bytes', $short];
        yield 'current key too long' => [['ENCRYPTION_KEY' => $long], 'ENCRYPTION_KEY must encode exactly 32 bytes', $long];
        yield 'current key not base64' => [['ENCRYPTION_KEY' => 'not*a*key'], 'ENCRYPTION_KEY must be base64url without padding', 'not*a*key'];
        yield 'current key padded' => [['ENCRYPTION_KEY' => $padded], 'ENCRYPTION_KEY must be base64url without padding', $padded];
        yield 'current key standard alphabet' => [['ENCRYPTION_KEY' => $standard], 'ENCRYPTION_KEY must be base64url without padding', $standard];
        yield 'previous key too short' => [
            ['ENCRYPTION_KEY' => $valid, 'ENCRYPTION_PREVIOUS_KEYS' => $short],
            'ENCRYPTION_PREVIOUS_KEYS must encode exactly 32 bytes',
            $short,
        ];
        yield 'previous key not base64' => [
            ['ENCRYPTION_KEY' => $valid, 'ENCRYPTION_PREVIOUS_KEYS' => self::encoded('old') . ',not*a*key'],
            'ENCRYPTION_PREVIOUS_KEYS must be base64url without padding',
            'not*a*key',
        ];
        yield 'previous keys with an empty entry' => [
            ['ENCRYPTION_KEY' => $valid, 'ENCRYPTION_PREVIOUS_KEYS' => self::encoded('old') . ', ,' . self::encoded('older')],
            'ENCRYPTION_PREVIOUS_KEYS has an empty entry.',
            self::encoded('old'),
        ];
        yield 'previous keys with a trailing comma' => [
            ['ENCRYPTION_KEY' => $valid, 'ENCRYPTION_PREVIOUS_KEYS' => self::encoded('old') . ','],
            'ENCRYPTION_PREVIOUS_KEYS has an empty entry.',
            self::encoded('old'),
        ];
        yield 'previous keys without a current key' => [
            ['ENCRYPTION_PREVIOUS_KEYS' => self::encoded('old')],
            'ENCRYPTION_PREVIOUS_KEYS is set without ENCRYPTION_KEY',
            self::encoded('old'),
        ];
    }

    /**
     * @param array<string, string> $values
     */
    #[DataProvider('invalidConfigurations')]
    public function test_an_unusable_configuration_fails_at_registration_without_echoing_the_key(
        array $values,
        string $message,
        string $keyMaterial,
    ): void {
        try {
            new PackageBootstrap()->register(new AppScope(), new Config($values));
            self::fail('Registration accepted an unusable configuration.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString($message, $e->getMessage());
            self::assertStringNotContainsString($keyMaterial, $e->getMessage());
            self::assertStringNotContainsString($values['ENCRYPTION_KEY'] ?? "\0", $e->getMessage());
            self::assertNull($e->getPrevious());
        }
    }

    private static function raw(string $seed): string
    {
        return hash('sha256', $seed, true);
    }

    private static function encoded(string $seed): string
    {
        return sodium_bin2base64(self::raw($seed), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
    }

    /**
     * 32 bytes whose standard base64 holds `+` and `/`, which base64url
     * does not.
     */
    private static function rawWithStandardOnlyCharacters(): string
    {
        return str_repeat("\xfb\xff\xbf", 10) . "\xfb\xff";
    }
}
