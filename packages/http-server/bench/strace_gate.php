<?php

declare(strict_types=1);

use Kinetis\HttpServer\Tests\Integration\Support\TestProject;
use Kinetis\HttpServer\Tests\Support\ServerProcess;
use Kinetis\HttpServer\Tests\Support\Wire;

require dirname(__DIR__) . '/vendor/autoload.php';

/**
 * Counts the system calls one request costs on a kept-alive connection
 * at steady state: the integration application served by
 * `bin/kinetis-serve`, one server process, strace attached to it while
 * REQUESTS requests follow each other on one connection. Prints the
 * calls made on that connection's descriptor, per kind and per request,
 * and exits non-zero unless each request took exactly one read and one
 * write.
 *
 * Needs strace and ptrace rights, for example:
 *   docker run --rm --cap-add SYS_PTRACE -v "$PWD":/app -w /app/packages/http-server <image with strace> php bench/strace_gate.php
 */
const REQUESTS = 200;
const WARMUP = 50;

$project = TestProject::create();
$server = ServerProcess::start($project->binary(), ['APP_ENV' => 'production', 'APP_CORES' => '1']);
$trace = sys_get_temp_dir() . '/kinetis-strace-' . bin2hex(random_bytes(4)) . '.txt';
$exit = 1;

try {
    /** @var array{pid: int} $probe */
    $probe = json_decode(Wire::request($server->hostPort, 'GET', '/pid')->body, true, flags: JSON_THROW_ON_ERROR);
    $worker = $probe['pid'];

    $socket = stream_socket_client("tcp://{$server->hostPort}", $errno, $errstr, 5.0) ?: throw new RuntimeException($errstr);
    stream_set_timeout($socket, 5);
    $request = "GET /hello HTTP/1.1\r\nHost: {$server->hostPort}\r\n\r\n";

    $exchange = static function () use ($socket, $request): void {
        Wire::writeAll($socket, $request);
        $wire = '';

        while (!str_ends_with($wire, 'hello world')) {
            $chunk = fread($socket, 65_536);

            if ($chunk === false || ($chunk === '' && feof($socket))) {
                throw new RuntimeException('The connection ended.');
            }

            $wire .= $chunk;
        }
    };

    for ($i = 0; $i < WARMUP; $i++) {
        $exchange();
    }

    $strace = proc_open(
        ['strace', '-f', '-p', (string) $worker, '-e', 'trace=read,write,recvfrom,sendto,recvmsg,sendmsg,readv,writev', '-s', '64', '-o', $trace],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
    );
    usleep(500_000);

    for ($i = 0; $i < REQUESTS; $i++) {
        $exchange();
    }

    usleep(300_000);
    proc_terminate($strace, \SIGINT);
    proc_close($strace);
    fclose($socket);

    $lines = file($trace, FILE_IGNORE_NEW_LINES) ?: [];
    $descriptor = null;

    foreach ($lines as $line) {
        if (preg_match('/(?:recvfrom|read)\((\d+), "GET \/hello/', $line, $match) === 1) {
            $descriptor = $match[1];

            break;
        }
    }

    if ($descriptor === null) {
        throw new RuntimeException("No read of a request was traced:\n" . implode("\n", array_slice($lines, 0, 20)));
    }

    $counts = [];

    foreach ($lines as $line) {
        if (preg_match('/\b(read|write|recvfrom|sendto|recvmsg|sendmsg|readv|writev)\(' . $descriptor . ',/', $line, $match) === 1) {
            $counts[$match[1]] = ($counts[$match[1]] ?? 0) + 1;
        }
    }

    ksort($counts);
    printf("%d requests on one kept-alive connection (fd %s of server process %d):\n", REQUESTS, $descriptor, $worker);

    foreach ($counts as $call => $count) {
        printf("  %-9s %5d  (%.2f per request)\n", $call, $count, $count / REQUESTS);
    }

    $reads = ($counts['recvfrom'] ?? 0) + ($counts['read'] ?? 0);
    $writes = ($counts['sendto'] ?? 0) + ($counts['write'] ?? 0);
    $other = array_sum($counts) - $reads - $writes;
    $exit = $reads === REQUESTS && $writes === REQUESTS && $other === 0 ? 0 : 1;
    echo $exit === 0 ? "PASS: one read and one write per request\n" : "FAIL: expected exactly one read and one write per request\n";
} finally {
    $server->stop();
    $project->remove();
    @unlink($trace);
}

exit($exit);
