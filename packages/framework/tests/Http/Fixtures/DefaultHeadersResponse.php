<?php

declare(strict_types=1);

namespace Kinetis\Tests\Http\Fixtures;

use Kinetis\Runtime\DefaultHeadersResponseInterface;
use Nyholm\Psr7\Response;

/**
 * A response that adds default headers as the interface specifies and
 * records each `withHeader()` and `withDefaultHeaders()` call made on it
 * or on a clone of it.
 */
final class DefaultHeadersResponse extends Response implements DefaultHeadersResponseInterface
{
    /**
     * @param \ArrayObject<int, array{string, mixed}> $calls
     * @param array<string, string> $headers
     */
    public function __construct(public readonly \ArrayObject $calls, array $headers = [])
    {
        parent::__construct(200, $headers);
    }

    #[\Override]
    public function withHeader($header, $value): static
    {
        $this->calls[] = ['withHeader', $header];

        return parent::withHeader($header, $value);
    }

    #[\Override]
    public function withDefaultHeaders(array $headers, string $lines): static
    {
        $this->calls[] = ['withDefaultHeaders', $headers, $lines];
        $response = $this;

        foreach ($headers as [$name, $value]) {
            if (!$response->hasHeader($name)) {
                $response = $response->added($name, $value);
            }
        }

        return $response;
    }

    private function added(string $name, string $value): static
    {
        return parent::withHeader($name, $value);
    }
}
