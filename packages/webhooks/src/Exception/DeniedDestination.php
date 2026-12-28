<?php

declare(strict_types=1);

namespace Kinetis\Webhooks\Exception;

use Amp\Socket\ConnectException;

/**
 * A webhook destination the SSRF guard refuses: a host resolving to a
 * loopback, private, link-local, shared, multicast or otherwise internal
 * address, a non-TCP socket, or a plain-http URL. A ConnectException, so
 * amphp's connection factory treats a refusal at connect time as the
 * failed connection it is.
 */
final class DeniedDestination extends ConnectException
{
    public static function address(string $host, string $address): self
    {
        return new self("Webhook destination \"{$host}\" resolves to {$address}, an address webhooks may not reach.");
    }

    public static function socket(string $uri): self
    {
        return new self("Webhook destination \"{$uri}\" is not a TCP host and port.");
    }

    public static function scheme(string $scheme): self
    {
        return new self(
            "Webhook endpoints must use https, not \"{$scheme}\"; WEBHOOKS_ALLOW_PRIVATE_NETWORKS admits http for development.",
        );
    }
}
