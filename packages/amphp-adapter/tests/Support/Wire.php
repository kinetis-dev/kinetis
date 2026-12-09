<?php

declare(strict_types=1);

namespace Kinetis\AmphpAdapter\Tests\Support;

use Kinetis\Testing\Runtime\WireResponse;
use RuntimeException;

/**
 * Raw HTTP/1.1 over a real socket, the way a client sends it: the tests
 * here assert what reaches the wire, so nothing between them and the
 * server rewrites a request or a response.
 */
final class Wire
{
    private function __construct() {}

    /**
     * Sends $raw and reads until the server closes the connection.
     *
     * @return array{0: string, 1: ?float} the response bytes and the
     *     seconds between the first and the last read carrying body bytes
     */
    public static function exchange(string $hostPort, string $raw, float $timeout = 15.0): array
    {
        $socket = @stream_socket_client("tcp://{$hostPort}", $errno, $errstr, 5.0);

        if ($socket === false) {
            throw new RuntimeException("Could not connect to {$hostPort}: {$errstr} ({$errno})");
        }

        stream_set_timeout($socket, (int) ceil($timeout));
        self::writeAll($socket, $raw);

        $wire = '';
        $bodyStartsAt = null;
        $firstBodyReadAt = null;
        $lastBodyReadAt = null;

        while (!feof($socket)) {
            $chunk = fread($socket, 65_536);

            if ($chunk === false || $chunk === '') {
                if (stream_get_meta_data($socket)['timed_out']) {
                    fclose($socket);

                    throw new RuntimeException("Timed out reading from {$hostPort}.");
                }

                continue;
            }

            $wire .= $chunk;

            if ($bodyStartsAt === null && ($separator = strpos($wire, "\r\n\r\n")) !== false) {
                $bodyStartsAt = $separator + 4;
            }

            if ($bodyStartsAt !== null && strlen($wire) > $bodyStartsAt) {
                $now = microtime(true);
                $firstBodyReadAt ??= $now;
                $lastBodyReadAt = $now;
            }
        }

        fclose($socket);

        if ($wire === '') {
            throw new RuntimeException("{$hostPort} closed the connection without a response.");
        }

        return [$wire, $firstBodyReadAt === null || $lastBodyReadAt === null ? null : $lastBodyReadAt - $firstBodyReadAt];
    }

    /**
     * A `Connection: close` request with the given headers and body.
     *
     * @param list<array{string, string}> $headers
     */
    public static function request(string $hostPort, string $method, string $target, array $headers = [], string $body = ''): WireResponse
    {
        [$wire, $span] = self::exchange($hostPort, self::raw($hostPort, $method, $target, $headers, $body));

        return self::parse($wire, $span);
    }

    /**
     * Sends every request at once, each on its own connection, and reads
     * the responses as they arrive.
     *
     * @param list<string> $raws complete requests, each with `Connection: close`
     * @return list<array{response: WireResponse, seconds: float, order: int}>
     *     by request position: the response, the seconds from sending to
     *     the server closing that connection, and the position in which
     *     it finished
     */
    public static function concurrently(string $hostPort, array $raws, float $timeout = 30.0): array
    {
        $sockets = [];
        $started = microtime(true);

        foreach ($raws as $index => $raw) {
            $socket = @stream_socket_client("tcp://{$hostPort}", $errno, $errstr, 5.0);

            if ($socket === false) {
                throw new RuntimeException("Could not connect to {$hostPort}: {$errstr} ({$errno})");
            }

            self::writeAll($socket, $raw);
            stream_set_blocking($socket, false);
            $sockets[$index] = $socket;
        }

        $buffers = array_fill_keys(array_keys($sockets), '');
        $results = [];
        $finished = 0;
        $deadline = $started + $timeout;

        while ($sockets !== []) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException('Timed out waiting for concurrent responses.');
            }

            $read = array_values($sockets);
            $write = null;
            $except = null;

            if (stream_select($read, $write, $except, 0, 100_000) === false) {
                throw new RuntimeException('stream_select() failed.');
            }

            foreach ($sockets as $index => $socket) {
                if (!in_array($socket, $read, true)) {
                    continue;
                }

                $chunk = fread($socket, 65_536);

                if (is_string($chunk) && $chunk !== '') {
                    $buffers[$index] .= $chunk;
                }

                if (feof($socket)) {
                    fclose($socket);
                    unset($sockets[$index]);
                    $results[$index] = [
                        'response' => self::parse($buffers[$index]),
                        'seconds' => microtime(true) - $started,
                        'order' => $finished++,
                    ];
                }
            }
        }

        ksort($results);

        return array_values($results);
    }

    /**
     * A complete `Connection: close` request.
     *
     * @param list<array{string, string}> $headers
     */
    public static function raw(string $hostPort, string $method, string $target, array $headers = [], string $body = ''): string
    {
        $lines = ["{$method} {$target} HTTP/1.1", "Host: {$hostPort}", 'Connection: close'];

        foreach ($headers as [$name, $value]) {
            $lines[] = "{$name}: {$value}";
        }

        if ($body !== '' || in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
            $lines[] = 'Content-Length: ' . strlen($body);
        }

        return implode("\r\n", $lines) . "\r\n\r\n" . $body;
    }

    public static function parse(string $wire, ?float $bodyArrivalSpan = null): WireResponse
    {
        $separator = strpos($wire, "\r\n\r\n");

        if ($separator === false) {
            throw new RuntimeException('Malformed HTTP response: ' . $wire);
        }

        $lines = explode("\r\n", substr($wire, 0, $separator));
        $body = substr($wire, $separator + 4);
        $statusLine = (string) array_shift($lines);

        if (preg_match('~^HTTP/\d\.\d (\d{3})~', $statusLine, $matches) !== 1) {
            throw new RuntimeException("Malformed status line: {$statusLine}");
        }

        $headers = [];
        $setCookies = [];
        $chunked = false;

        foreach ($lines as $line) {
            [$name, $value] = array_map(trim(...), explode(':', $line, 2) + [1 => '']);

            if (strcasecmp($name, 'Set-Cookie') === 0) {
                $setCookies[] = $value;

                continue;
            }

            if (strcasecmp($name, 'Transfer-Encoding') === 0 && strcasecmp($value, 'chunked') === 0) {
                $chunked = true;
            }

            $headers[] = [$name, $value];
        }

        return new WireResponse((int) $matches[1], $headers, $setCookies, $chunked ? self::dechunk($body) : $body, $bodyArrivalSpan);
    }

    /**
     * @param resource $socket
     */
    public static function writeAll($socket, string $data): void
    {
        $offset = 0;
        $length = strlen($data);

        while ($offset < $length) {
            $written = @fwrite($socket, substr($data, $offset));

            if ($written === false || $written === 0) {
                throw new RuntimeException("Could not send the full request: the write failed after {$offset} of {$length} bytes.");
            }

            $offset += $written;
        }
    }

    private static function dechunk(string $body): string
    {
        $out = '';
        $offset = 0;
        $length = strlen($body);

        while ($offset < $length) {
            $lineEnd = strpos($body, "\r\n", $offset);

            if ($lineEnd === false) {
                break;
            }

            $size = (int) hexdec(trim(substr($body, $offset, $lineEnd - $offset)));

            if ($size === 0) {
                break;
            }

            $out .= substr($body, $lineEnd + 2, $size);
            $offset = $lineEnd + 2 + $size + 2;
        }

        return $out;
    }
}
