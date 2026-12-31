<?php

declare(strict_types=1);

namespace Kinetis\HttpServer\Tests\Integration\App\Http;

use Fiber;
use Kinetis\Async\Timer;
use Kinetis\Http\Attributes\Body;
use Kinetis\Http\Attributes\Get;
use Kinetis\Http\Attributes\Head;
use Kinetis\Http\Attributes\Post;
use Kinetis\Http\Attributes\QueryMethod;
use Kinetis\Http\EventStream;
use Kinetis\Http\Responses\PlainTextResponse;
use Kinetis\Http\ServerEvent;
use Kinetis\Http\StreamedResponse;
use Kinetis\Runtime\ClientConnectionInterface;
use Kinetis\Runtime\ResponseWriter;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Revolt\EventLoop;
use RuntimeException;

/** Routes the runtime tests drive on their own. */
final class ProbeController
{
    /**
     * How many requests each Fiber has served, held weakly so a Fiber
     * that ends leaves nothing behind: a count above one is a Fiber
     * reused across requests, not a new one at a reused object id.
     *
     * @var \WeakMap<Fiber<mixed, mixed, mixed, mixed>, int>|null
     */
    private static ?\WeakMap $servedBy = null;

    /**
     * @return array{pid: int, fiberRequests: int}
     */
    #[Get('/pid')]
    public function pid(): array
    {
        $fiber = Fiber::getCurrent();
        $served = 0;

        if ($fiber !== null) {
            self::$servedBy ??= new \WeakMap();
            $served = self::$servedBy[$fiber] = (self::$servedBy[$fiber] ?? 0) + 1;
        }

        return ['pid' => getmypid(), 'fiberRequests' => $served];
    }

    /**
     * The event-loop driver this process runs on, and the process.
     *
     * @return array{driver: string, pid: int}
     */
    #[Get('/loop')]
    public function loop(): array
    {
        return ['driver' => EventLoop::getDriver()::class, 'pid' => (int) getmypid()];
    }

    /**
     * Sleeps `?seconds=`, then writes `done` to the file `?record=`
     * names, so a test sees whether the request ran to its end.
     *
     * @return array{slept: float}
     */
    #[Get('/slow/record')]
    public function slowRecord(ServerRequestInterface $request): array
    {
        $seconds = (float) ($request->getQueryParams()['seconds'] ?? 1);
        Timer::delay($seconds);
        file_put_contents((string) ($request->getQueryParams()['record'] ?? ''), 'done');

        return ['slept' => $seconds];
    }

    /**
     * @return array{slept: float, pid: int}
     */
    #[Get('/slow')]
    public function slow(ServerRequestInterface $request): array
    {
        $seconds = (float) ($request->getQueryParams()['seconds'] ?? 1);
        Timer::delay($seconds);

        return ['slept' => $seconds, 'pid' => getmypid()];
    }

    #[Get('/throw')]
    public function throw(): never
    {
        throw new RuntimeException('SENSITIVE_INTERNAL_DETAIL');
    }

    #[Get('/hello')]
    public function hello(): ResponseInterface
    {
        return PlainTextResponse::create('hello world', 200, ['X-Hello' => 'yes']);
    }

    #[Get('/sized')]
    public function sized(): ResponseInterface
    {
        return PlainTextResponse::create('hello world', 200, ['X-Route' => 'get']);
    }

    /**
     * A HEAD answer that declares the GET length without building the
     * body; it wins over the GET route on the same path.
     */
    #[Head('/sized')]
    public function sizedHead(): ResponseInterface
    {
        return PlainTextResponse::create('', 200, ['Content-Length' => '11', 'X-Route' => 'head']);
    }

    /**
     * @return array{term: string, limit: int}
     */
    #[QueryMethod('/search')]
    public function search(#[Body] SearchCriteria $criteria): array
    {
        return ['term' => $criteria->term, 'limit' => $criteria->limit];
    }

    /**
     * @return array{bytes: int}
     */
    #[Post('/echo')]
    public function echo(ServerRequestInterface $request): array
    {
        return ['bytes' => strlen((string) $request->getBody())];
    }

    /**
     * Answers without reading the body the request declared.
     */
    #[Post('/ignore')]
    public function ignore(): ResponseInterface
    {
        return PlainTextResponse::create('ignored');
    }

    #[Get('/stream')]
    public function stream(): ResponseInterface
    {
        return new StreamedResponse(PlainTextResponse::create(''), static function (ResponseWriter $writer): void {
            foreach (['one', 'two', 'three'] as $chunk) {
                $writer->write("{$chunk}\n");
            }
        });
    }

    #[Get('/events')]
    public function events(ClientConnectionInterface $connection): ResponseInterface
    {
        return EventStream::response([new ServerEvent('one'), new ServerEvent('two', id: '2')], $connection);
    }
}
