<?php

declare(strict_types=1);

namespace Kinetis\Tests\Http\Fixtures;

use Kinetis\Runtime\PathRequestInterface;
use Nyholm\Psr7\ServerRequest;
use Psr\Http\Message\UriInterface;

/**
 * A request for `/` that answers uriPath() as told and counts each
 * getUri() call made on it.
 */
final class PathReportingRequest extends ServerRequest implements PathRequestInterface
{
    public int $uriReads = 0;

    public function __construct(private readonly string $path)
    {
        parent::__construct('GET', '/');
    }

    #[\Override]
    public function uriPath(): string
    {
        return $this->path;
    }

    #[\Override]
    public function getUri(): UriInterface
    {
        $this->uriReads++;

        return parent::getUri();
    }
}
