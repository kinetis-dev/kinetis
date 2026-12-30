<?php

declare(strict_types=1);

namespace Kinetis\Passkeys\Tests\Fixtures;

/** The few CBOR items (RFC 8949) an attestation object and a COSE key use. */
final class Cbor
{
    public static function int(int $value): string
    {
        return $value >= 0 ? self::head(0, $value) : self::head(1, -1 - $value);
    }

    public static function bytes(string $value): string
    {
        return self::head(2, \strlen($value)) . $value;
    }

    public static function text(string $value): string
    {
        return self::head(3, \strlen($value)) . $value;
    }

    /**
     * @param list<array{string, string}> $pairs encoded key and value items
     */
    public static function map(array $pairs): string
    {
        $encoded = self::head(5, \count($pairs));

        foreach ($pairs as [$key, $value]) {
            $encoded .= $key . $value;
        }

        return $encoded;
    }

    private static function head(int $major, int $length): string
    {
        $type = $major << 5;

        return match (true) {
            $length < 24 => \chr($type | $length),
            $length < 0x100 => \chr($type | 24) . \chr($length),
            $length < 0x10000 => \chr($type | 25) . \pack('n', $length),
            default => \chr($type | 26) . \pack('N', $length),
        };
    }
}
