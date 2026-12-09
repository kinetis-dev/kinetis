<?php

declare(strict_types=1);

namespace Kinetis\AmphpAdapter;

use Amp\Http\HttpStatus;
use Amp\Http\Server\ErrorHandler;
use Amp\Http\Server\Request;
use Amp\Http\Server\Response;
use Kinetis\Http\Responses\ErrorResponse;

/**
 * The responses amphp's driver sends on its own, before or instead of
 * the application: a request line or header it cannot parse (`400`),
 * headers past its limit (`431`), a body past its outer limit (`413`),
 * a shutdown that refuses a request (`503`). Each is the JSON error body
 * a Kinetis application answers with, carrying the status's standard
 * reason phrase and nothing from the request.
 *
 * @internal
 */
final class KinetisErrorHandler implements ErrorHandler
{
    #[\Override]
    public function handleError(int $status, ?string $reason = null, ?Request $request = null): Response
    {
        return MessageMapper::toAmphpResponse(ErrorResponse::create($status, HttpStatus::getReason($status)));
    }
}
