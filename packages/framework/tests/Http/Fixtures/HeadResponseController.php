<?php

declare(strict_types=1);

namespace Kinetis\Tests\Http\Fixtures;

use Kinetis\Http\Attributes\Get;
use Kinetis\Http\Responses\PlainTextResponse;
use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;

/** Responses whose HEAD answer keeps the length its handler declared, or has none. */
final readonly class HeadResponseController
{
    #[Get('/sized')]
    public function sized(): ResponseInterface
    {
        return PlainTextResponse::create('', 200, ['Content-Length' => '11']);
    }

    #[Get('/no-content')]
    public function noContent(): ResponseInterface
    {
        return new Response(204);
    }
}
