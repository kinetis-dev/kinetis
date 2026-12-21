<?php

declare(strict_types=1);

namespace Kinetis\Runtime;

/**
 * Opted into by a ServerRequestInterface whose runtime already knows,
 * from the message it parsed, that the request carries no body and
 * declares none. {@see \Kinetis\Http\Middleware\RequestBodyMiddleware}
 * then hands it on without a header lookup or opening its body stream.
 *
 * `isBodyless()` answers for the instance it is called on: true only
 * when that instance has no `Transfer-Encoding`, no `Content-Length`
 * other than `0`, no `Content-Type`, and a seekable body of size 0. A
 * `with*()` clone answers for its own headers and body. False is always
 * a correct answer: the middleware then applies its generic check, as it
 * does for every request that does not implement this interface.
 */
interface BodylessRequestInterface
{
    public function isBodyless(): bool;
}
