<?php

declare(strict_types=1);

namespace Kinetis\Tests\Http\Fixtures;

use Kinetis\Runtime\BodylessRequestInterface;
use Nyholm\Psr7\ServerRequest;
use Psr\Http\Message\StreamInterface;

/**
 * A request that answers isBodyless() as told and records each header
 * or body read made on it.
 */
final class BodylessReportingRequest extends ServerRequest implements BodylessRequestInterface
{
    /** @var list<string> */
    public array $reads = [];

    /**
     * @param array<string, string> $headers
     */
    public function __construct(private readonly bool $bodyless, array $headers = [])
    {
        parent::__construct('GET', '/', $headers);
        // The parent constructor reads its own Host header.
        $this->reads = [];
    }

    #[\Override]
    public function isBodyless(): bool
    {
        return $this->bodyless;
    }

    #[\Override]
    public function hasHeader($header): bool
    {
        $this->reads[] = 'hasHeader';

        return parent::hasHeader($header);
    }

    #[\Override]
    public function getHeaderLine($header): string
    {
        $this->reads[] = 'getHeaderLine';

        return parent::getHeaderLine($header);
    }

    #[\Override]
    public function getBody(): StreamInterface
    {
        $this->reads[] = 'getBody';

        return parent::getBody();
    }
}
