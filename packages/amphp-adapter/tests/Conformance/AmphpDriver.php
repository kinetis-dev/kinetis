<?php

declare(strict_types=1);

namespace Kinetis\AmphpAdapter\Tests\Conformance;

use Kinetis\AmphpAdapter\AmphpAdapter;
use Kinetis\AmphpAdapter\Tests\Support\ServerProcess;
use Kinetis\AmphpAdapter\Tests\Support\Wire;
use Kinetis\Runtime\RuntimeAdapterInterface;
use Kinetis\Testing\Runtime\AdapterRejection;
use Kinetis\Testing\Runtime\ObservedRequest;
use Kinetis\Testing\Runtime\Outcome;
use Kinetis\Testing\Runtime\ResponseSpec;
use Kinetis\Testing\Runtime\RuntimeAdapterDriver;
use Kinetis\Testing\Runtime\WireRequest;
use Kinetis\Testing\Runtime\WireResponse;

/**
 * Drives AmphpAdapter through a real server process: the supervisor,
 * one forked child and amphp's HTTP/1.1 driver, over a real socket.
 */
final class AmphpDriver implements RuntimeAdapterDriver
{
    private const string CLIENT_IP = '127.0.0.1';

    private ?ServerProcess $server = null;

    private function __construct(
        private readonly string $stateDir,
    ) {}

    public static function create(): self
    {
        $stateDir = sys_get_temp_dir() . '/kinetis-amphp-conformance-' . bin2hex(random_bytes(8));
        mkdir($stateDir);

        return new self($stateDir);
    }

    public function start(): void
    {
        $this->server = ServerProcess::start(__DIR__ . '/Fixtures/server.php', [
            'KINETIS_CONFORMANCE_STATE_DIR' => $this->stateDir,
            // Loopback only: the peer this driver connects from, so the
            // forwarded-scheme cases run against a real trusted edge.
            'TRUSTED_PROXIES' => '127.0.0.1/32,::1/128',
        ]);
    }

    public function server(): ServerProcess
    {
        return $this->server ?? throw new \LogicException('The conformance server is not running.');
    }

    public function stop(): void
    {
        $this->server?->stop();
        $this->server = null;

        foreach (glob($this->stateDir . '/*.json') ?: [] as $file) {
            unlink($file);
        }

        if (is_dir($this->stateDir)) {
            rmdir($this->stateDir);
        }
    }

    #[\Override]
    public function dispatch(WireRequest $request, ResponseSpec $response): Outcome
    {
        $id = bin2hex(random_bytes(16));
        [$wire, $span] = Wire::exchange($this->server()->hostPort, $this->rawHttpRequest($request, $response, $id));

        $observedFile = "{$this->stateDir}/{$id}.json";
        $observed = null;

        if (is_file($observedFile)) {
            /** @var array<string, mixed> $data */
            $data = json_decode((string) file_get_contents($observedFile), true, flags: JSON_THROW_ON_ERROR);
            $observed = ObservedRequest::fromArray($data);
            unlink($observedFile);
        }

        return new Outcome($observed, self::asRejectionIfStreamingRefused(Wire::parse($wire, $span)));
    }

    /**
     * The refusal of a streamed response is an ordinary `501` on the
     * wire, recognized by the exact body the adapter sends with it.
     */
    private static function asRejectionIfStreamingRefused(WireResponse $response): WireResponse|AdapterRejection
    {
        $expected = json_encode(['error' => RuntimeAdapterInterface::STREAMING_NOT_SUPPORTED_MESSAGE], JSON_THROW_ON_ERROR);

        if ($response->status !== 501 || $response->body !== $expected) {
            return $response;
        }

        return new AdapterRejection(AmphpAdapter::class, RuntimeAdapterInterface::STREAMING_NOT_SUPPORTED_MESSAGE);
    }

    #[\Override]
    public function expectedClientIp(): string
    {
        return self::CLIENT_IP;
    }

    #[\Override]
    public function supportsStreaming(): bool
    {
        // An emitter writes with echo and flush(), which reach this
        // process's standard output, not the client; see AmphpAdapter.
        return false;
    }

    #[\Override]
    public function expectedScheme(): string
    {
        return 'http';
    }

    #[\Override]
    public function preservesCookieOrder(): bool
    {
        return true;
    }

    #[\Override]
    public function trustsTheConnectingClient(): bool
    {
        // The server is started with a loopback-only TRUSTED_PROXIES.
        return true;
    }

    #[\Override]
    public function supportsPlaintextRequests(): bool
    {
        return true;
    }

    private function rawHttpRequest(WireRequest $request, ResponseSpec $response, string $id): string
    {
        $target = $request->path . ($request->queryString !== '' ? '?' . $request->queryString : '');
        $host = self::declaredHost($request) ?? $this->server()->hostPort;

        $lines = [
            "{$request->method} {$target} HTTP/1.1",
            "Host: {$host}",
            'Connection: close',
            "X-Conformance-Id: {$id}",
            'X-Conformance-Response: ' . base64_encode(json_encode($response->toArray(), JSON_THROW_ON_ERROR)),
        ];

        foreach ($request->headers as [$name, $value]) {
            if (strcasecmp($name, 'Host') !== 0) {
                $lines[] = "{$name}: {$value}";
            }
        }

        if ($request->cookies !== []) {
            $lines[] = 'Cookie: ' . implode('; ', $request->cookies);
        }

        $declaresLength = array_any($request->headers, static fn (array $pair): bool => strcasecmp($pair[0], 'Content-Length') === 0);

        if (!$declaresLength && ($request->body !== '' || in_array($request->method, ['POST', 'PUT', 'PATCH'], true))) {
            $lines[] = 'Content-Length: ' . strlen($request->body);
        }

        return implode("\r\n", $lines) . "\r\n\r\n" . $request->body;
    }

    private static function declaredHost(WireRequest $request): ?string
    {
        foreach ($request->headers as [$name, $value]) {
            if (strcasecmp($name, 'Host') === 0) {
                return $value;
            }
        }

        return null;
    }
}
