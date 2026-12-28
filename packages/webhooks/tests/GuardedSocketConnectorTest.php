<?php

declare(strict_types=1);

namespace Kinetis\Webhooks\Tests;

use Amp\Socket\ClientTlsContext;
use Amp\Socket\ConnectContext;
use Amp\Socket\ConnectException;
use Amp\Socket\InternetAddress;
use Kinetis\Webhooks\AddressPolicy;
use Kinetis\Webhooks\Exception\DeniedDestination;
use Kinetis\Webhooks\GuardedSocketConnector;
use Kinetis\Webhooks\Tests\Fixtures\RecordingConnector;
use Kinetis\Webhooks\Tests\Fixtures\StaticResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GuardedSocketConnectorTest extends TestCase
{
    private const string PUBLIC_V4 = '93.184.215.14';

    private const string PUBLIC_V6 = '2606:2800:21f:cb07:6820:80da:af6b:8b2c';

    /**
     * @param array<string, list<string>> $answers
     * @return array{GuardedSocketConnector, RecordingConnector}
     */
    private static function guard(array $answers, bool $allowPrivateNetworks = false): array
    {
        $dialler = new RecordingConnector();

        return [new GuardedSocketConnector($allowPrivateNetworks, new StaticResolver($answers), $dialler), $dialler];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function deniedAddresses(): iterable
    {
        foreach ([
            '127.0.0.1', '127.255.255.254', '10.0.0.1', '172.16.0.1', '172.31.255.255', '192.168.1.1',
            '169.254.169.254', '100.64.0.1', '100.127.255.255', '0.0.0.0', '0.1.2.3', '224.0.0.1',
            '239.255.255.250', '255.255.255.255',
            '::', '::1', 'fe80::1', 'febf::1', 'fec0::1', 'fc00::1', 'fd00:ec2::254', 'ff02::1',
            '::ffff:127.0.0.1', '::ffff:7f00:1', '::ffff:10.0.0.1', '::ffff:169.254.169.254',
            '::127.0.0.1', '64:ff9b::a9fe:a9fe',
        ] as $address) {
            yield $address => [$address];
        }
    }

    #[DataProvider('deniedAddresses')]
    public function test_the_policy_denies_internal_addresses(string $address): void
    {
        self::assertTrue(AddressPolicy::isDenied($address));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function publicAddresses(): iterable
    {
        foreach ([self::PUBLIC_V4, '8.8.8.8', '100.63.255.255', '100.128.0.0', '172.15.255.255', '172.32.0.0', '169.253.0.1', '11.0.0.1', self::PUBLIC_V6, '2001:4860:4860::8888', '::ffff:8.8.8.8'] as $address) {
            yield $address => [$address];
        }
    }

    #[DataProvider('publicAddresses')]
    public function test_the_policy_admits_public_addresses(string $address): void
    {
        self::assertFalse(AddressPolicy::isDenied($address));
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function internalAnswers(): iterable
    {
        yield 'loopback' => [['127.0.0.1']];
        yield 'RFC 1918' => [['10.0.0.1']];
        yield 'metadata' => [['169.254.169.254']];
        yield 'IPv4-mapped loopback' => [['::ffff:127.0.0.1']];
        yield 'public, then private' => [[self::PUBLIC_V4, '10.0.0.1']];
        yield 'public IPv4, private IPv6' => [[self::PUBLIC_V4, 'fd00::1']];
    }

    /**
     * @param list<string> $addresses
     */
    #[DataProvider('internalAnswers')]
    public function test_a_hostname_with_any_internal_address_is_refused_before_dialling(array $addresses): void
    {
        [$guard, $dialler] = self::guard(['receiver.test' => $addresses]);

        try {
            $guard->connect('tcp://receiver.test:443');
            self::fail('The connection was attempted.');
        } catch (DeniedDestination $e) {
            self::assertStringContainsString('receiver.test', $e->getMessage());
        }

        self::assertSame([], $dialler->dialled);
    }

    public function test_an_internal_ip_literal_is_refused_without_asking_the_resolver(): void
    {
        $resolver = new StaticResolver([]);
        $guard = new GuardedSocketConnector(false, $resolver, new RecordingConnector());

        foreach (['tcp://127.0.0.1:443', 'tcp://[::1]:443', 'tcp://[::ffff:10.0.0.1]:80', 'tcp://169.254.169.254:80'] as $uri) {
            try {
                $guard->connect($uri);
                self::fail("{$uri} was dialled.");
            } catch (DeniedDestination) {
            }
        }

        self::assertSame([], $resolver->asked);
    }

    public function test_a_socket_address_object_is_vetted_too(): void
    {
        [$guard] = self::guard([]);

        $this->expectException(DeniedDestination::class);
        $guard->connect(new InternetAddress('127.0.0.1', 443));
    }

    public function test_a_non_tcp_uri_is_refused(): void
    {
        [$guard] = self::guard([]);

        $this->expectException(DeniedDestination::class);
        $guard->connect('unix:///var/run/docker.sock');
    }

    /**
     * The dial names the vetted address, IPv4 first, and carries the
     * caller's own context: the TLS peer name stays the URL host.
     */
    public function test_a_public_host_is_dialled_at_its_vetted_addresses_with_the_callers_context(): void
    {
        [$guard, $dialler] = self::guard(['receiver.test' => [self::PUBLIC_V6, self::PUBLIC_V4]]);
        $context = new ConnectContext()->withTlsContext(new ClientTlsContext('receiver.test'));

        try {
            $guard->connect('tcp://receiver.test:8443', $context);
            self::fail('The recording dialler refuses every connection.');
        } catch (ConnectException $e) {
            self::assertNotInstanceOf(DeniedDestination::class, $e);
        }

        self::assertSame(
            ['tcp://' . self::PUBLIC_V4 . ':8443', 'tcp://[' . self::PUBLIC_V6 . ']:8443'],
            array_column($dialler->dialled, 0),
        );
        self::assertSame($context, $dialler->dialled[0][1]);
        self::assertSame('receiver.test', $dialler->dialled[0][1]?->getTlsContext()?->getPeerName());
    }

    public function test_an_unresolvable_host_is_a_connect_failure_rather_than_a_refusal(): void
    {
        [$guard] = self::guard([]);

        try {
            $guard->resolve('missing.test');
            self::fail('An unresolvable name resolved.');
        } catch (ConnectException $e) {
            self::assertNotInstanceOf(DeniedDestination::class, $e);
        }
    }

    public function test_allowing_private_networks_admits_internal_addresses(): void
    {
        [$guard, $dialler] = self::guard(['receiver.test' => ['127.0.0.1']], allowPrivateNetworks: true);

        self::assertSame(['127.0.0.1'], $guard->resolve('receiver.test'));

        try {
            $guard->connect('tcp://receiver.test:80');
        } catch (ConnectException) {
        }

        self::assertSame(['tcp://127.0.0.1:80'], array_column($dialler->dialled, 0));
    }
}
