<?php

declare(strict_types=1);

namespace Kinetis\Webhooks;

/**
 * The addresses a webhook may not reach, matched on inet_pton()'s binary
 * form, so every textual spelling of an address is the same address.
 *
 * An IPv4 address embedded in IPv6 (IPv4-mapped ::ffff:0:0/96,
 * IPv4-compatible ::/96, NAT64 64:ff9b::/96) is judged as that IPv4
 * address: the kernel or a NAT64 gateway delivers it there.
 *
 * @internal GuardedSocketConnector's policy.
 */
final class AddressPolicy
{
    /** @var list<array{string, int}> network and prefix length */
    private const array DENIED_V4 = [
        ['0.0.0.0', 8],          // "this network", unspecified
        ['10.0.0.0', 8],         // RFC 1918
        ['100.64.0.0', 10],      // RFC 6598 shared address space
        ['127.0.0.0', 8],        // loopback
        ['169.254.0.0', 16],     // link-local, cloud metadata
        ['172.16.0.0', 12],      // RFC 1918
        ['192.168.0.0', 16],     // RFC 1918
        ['224.0.0.0', 4],        // multicast
        ['255.255.255.255', 32], // limited broadcast
    ];

    /**
     * :: and ::1 (unspecified and loopback) fall in the IPv4-compatible
     * ::/96 below and are judged as 0.0.0.0 and 0.0.0.1, both in 0/8.
     *
     * @var list<array{string, int}>
     */
    private const array DENIED_V6 = [
        ['fe80::', 10],          // link-local
        ['fec0::', 10],          // deprecated site-local
        ['fc00::', 7],           // unique local, EC2 metadata fd00:ec2::254 included
        ['ff00::', 8],           // multicast
    ];

    /** @var list<string> /96 prefixes whose last 32 bits are an IPv4 address */
    private const array EMBEDDED_V4_PREFIXES = ['::ffff:0:0', '::', '64:ff9b::'];

    private function __construct() {}

    /**
     * $address is an IP literal without brackets. Anything that is not
     * one is denied: there is no address to vet.
     */
    public static function isDenied(string $address): bool
    {
        $binary = filter_var($address, FILTER_VALIDATE_IP) !== false ? inet_pton($address) : false;

        if ($binary === false) {
            return true;
        }

        if (\strlen($binary) === 4) {
            return self::matchesAny($binary, self::DENIED_V4);
        }

        foreach (self::EMBEDDED_V4_PREFIXES as $prefix) {
            if (self::inNetwork($binary, (string) inet_pton($prefix), 96)) {
                return self::matchesAny(substr($binary, 12), self::DENIED_V4);
            }
        }

        return self::matchesAny($binary, self::DENIED_V6);
    }

    /**
     * @param list<array{string, int}> $networks
     */
    private static function matchesAny(string $binary, array $networks): bool
    {
        foreach ($networks as [$network, $prefixLength]) {
            if (self::inNetwork($binary, (string) inet_pton($network), $prefixLength)) {
                return true;
            }
        }

        return false;
    }

    private static function inNetwork(string $binary, string $network, int $prefixLength): bool
    {
        $wholeBytes = intdiv($prefixLength, 8);

        if (strncmp($binary, $network, $wholeBytes) !== 0) {
            return false;
        }

        $remainingBits = $prefixLength % 8;

        if ($remainingBits === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remainingBits)) & 0xFF;

        return (\ord($binary[$wholeBytes]) & $mask) === (\ord($network[$wholeBytes]) & $mask);
    }
}
