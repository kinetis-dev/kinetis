<?php

declare(strict_types=1);

namespace Kinetis\Neuron\Tests\Durable;

use RuntimeException;

/**
 * The scripted stub provider (Fixtures/durable-provider-server.php) under
 * `php -S`, with the log of every request it received.
 */
final class ProviderServer
{
    /** @var resource */
    private $process;

    public readonly string $base;

    public readonly string $log;

    public function __construct(int $port)
    {
        $this->base = "http://127.0.0.1:{$port}/v1";
        $this->log = tempnam(sys_get_temp_dir(), 'durable-provider-') ?: throw new RuntimeException('No temp file.');

        $process = proc_open(
            ['php', '-S', "127.0.0.1:{$port}", \dirname(__DIR__) . '/Fixtures/durable-provider-server.php'],
            [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
            $pipes,
            null,
            ['DURABLE_PROVIDER_LOG' => $this->log] + getenv(),
        );

        if (!\is_resource($process)) {
            throw new RuntimeException('The stub provider did not start.');
        }
        $this->process = $process;

        for ($i = 0; $i < 100; $i++) {
            $socket = @fsockopen('127.0.0.1', $port, $errno, $error, 0.1);
            if ($socket !== false) {
                fclose($socket);

                return;
            }
            usleep(50_000);
        }

        throw new RuntimeException("The stub provider is not listening on port {$port}.");
    }

    /**
     * @return list<array<string, mixed>> the request bodies, in arrival order
     */
    public function requests(): array
    {
        $lines = array_filter(explode("\n", (string) file_get_contents($this->log)));

        return array_values(array_map(static fn (string $line): array => (array) json_decode($line, true), $lines));
    }

    public function stop(): void
    {
        proc_terminate($this->process);
        proc_close($this->process);
        @unlink($this->log);
    }
}
