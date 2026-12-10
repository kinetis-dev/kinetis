<?php

declare(strict_types=1);

namespace Kinetis\AmphpAdapter\Tests\Integration\App\Http;

use Fiber;
use Generator;
use Kinetis\Async\Timer;
use Kinetis\Container\RequestScope;
use Kinetis\Http\Attributes\Get;
use Kinetis\Http\EventStream;
use Kinetis\Http\Responses\PlainTextResponse;
use Kinetis\Http\ServerEvent;
use Kinetis\Http\StreamedResponse;
use Kinetis\Runtime\ClientConnectionInterface;
use Kinetis\Runtime\Exception\ClientGoneException;
use Kinetis\Runtime\ResponseWriter;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;

/**
 * Streamed responses the streaming tests drive over a real socket. What
 * a stream did after its client left is recorded per `?token=` and read
 * back from `/stream/record`; the test server runs one process.
 */
final class StreamController
{
    /**
     * What each token's stream recorded: the bytes its emitter had
     * written, the failure that ended it, and how often its request
     * scope was released.
     *
     * @var array<string, array{written: int, ended: ?string, released: int}>
     */
    private static array $records = [];

    public function __construct(
        private readonly RequestScope $scope,
    ) {}

    /**
     * The Fiber that dispatched the request and the one the emitter
     * runs on, by object id.
     */
    #[Get('/stream/fibers')]
    public function fibers(): ResponseInterface
    {
        $dispatch = Fiber::getCurrent();

        return new StreamedResponse(PlainTextResponse::create(''), static function (ResponseWriter $writer) use ($dispatch): void {
            $writer->write(json_encode([
                'dispatch' => $dispatch === null ? null : spl_object_id($dispatch),
                'emitter' => ($emitter = Fiber::getCurrent()) === null ? null : spl_object_id($emitter),
                'same' => $emitter === $dispatch,
            ], JSON_THROW_ON_ERROR));
        });
    }

    /**
     * Waits one second before its first byte.
     */
    #[Get('/stream/late')]
    public function late(): ResponseInterface
    {
        return new StreamedResponse(PlainTextResponse::create('', 200, ['X-Late' => 'yes']), static function (ResponseWriter $writer): void {
            Timer::delay(1.0);
            $writer->write('late');
        });
    }

    /**
     * `?mib=` mebibytes in 64 KiB chunks, each chunk the decimal index of
     * its first byte, padded.
     */
    #[Get('/stream/large')]
    public function large(ServerRequestInterface $request): ResponseInterface
    {
        $token = self::token($request);
        $bytes = (int) ($request->getQueryParams()['mib'] ?? 10) * 1024 * 1024;
        $this->record($token);

        return new StreamedResponse(PlainTextResponse::create(''), static function (ResponseWriter $writer) use ($token, $bytes): void {
            for ($offset = 0; $offset < $bytes; $offset += 65_536) {
                $writer->write(str_pad((string) $offset, 65_536, '.'));
                self::$records[$token]['written'] = $offset + 65_536;
            }
        });
    }

    /**
     * One chunk, then a failure.
     */
    #[Get('/stream/failing')]
    public function failing(): ResponseInterface
    {
        return new StreamedResponse(PlainTextResponse::create(''), static function (ResponseWriter $writer): void {
            $writer->write('one');
            Timer::delay(0.05);

            throw new RuntimeException('the stream failed after its first chunk');
        });
    }

    /**
     * An event every 50 ms until the client leaves.
     */
    #[Get('/events/forever')]
    public function forever(ServerRequestInterface $request, ClientConnectionInterface $connection): ResponseInterface
    {
        $token = self::token($request);
        $this->record($token);

        $events = (static function () use ($token): Generator {
            for ($i = 0; ; $i++) {
                yield new ServerEvent((string) $i);
                self::$records[$token]['written']++;
                Timer::delay(0.05);
            }
        })();

        $stream = EventStream::response($events, $connection);

        return new StreamedResponse($stream, static function (ResponseWriter $writer) use ($stream, $token): void {
            try {
                ($stream->getEmitter())($writer);
            } catch (ClientGoneException $e) {
                self::$records[$token]['ended'] = $e::class;

                throw $e;
            }
        });
    }

    /**
     * One event, `?silence=` seconds of nothing, and another, with a
     * heartbeat every `?heartbeat=` seconds.
     */
    #[Get('/events/silent')]
    public function silent(ServerRequestInterface $request, ClientConnectionInterface $connection): ResponseInterface
    {
        $silence = (float) ($request->getQueryParams()['silence'] ?? 16.5);
        $heartbeat = (float) ($request->getQueryParams()['heartbeat'] ?? 15.0);

        $events = (static function () use ($silence): Generator {
            yield new ServerEvent('before');
            Timer::delay($silence);
            yield new ServerEvent('after');
        })();

        return EventStream::response($events, $connection, $heartbeat);
    }

    /**
     * @return array{written: int, ended: ?string, released: int}
     */
    #[Get('/stream/record')]
    public function readRecord(ServerRequestInterface $request): array
    {
        return self::$records[self::token($request)] ?? ['written' => -1, 'ended' => null, 'released' => -1];
    }

    private function record(string $token): void
    {
        self::$records[$token] = ['written' => 0, 'ended' => null, 'released' => 0];
        $this->scope->onDispose(static function () use ($token): void {
            self::$records[$token]['released']++;
        });
    }

    private static function token(ServerRequestInterface $request): string
    {
        return (string) ($request->getQueryParams()['token'] ?? '');
    }
}
