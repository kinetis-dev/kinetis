<?php

declare(strict_types=1);

namespace Kinetis\McpDocs\Exception;

use RuntimeException;

/**
 * A documentation file that could not be served: a transport failure, a
 * 429 or 5xx with no cached copy to fall back on, a missing file, any
 * other status (a redirect included: the client follows none), a body
 * past the size cap, or a body that is not UTF-8. The message names the
 * URL and the reason, and is what a client is told.
 */
final class DocsFetchException extends RuntimeException
{
    public static function transportFailed(string $url, string $reason): self
    {
        return new self("Could not fetch {$url}: {$reason}");
    }

    public static function notFound(string $url): self
    {
        return new self("Could not fetch {$url}: the file does not exist (404).");
    }

    /**
     * The origin is throttling or failing and nothing is cached. GitHub's
     * own Retry-After, when it sends one, is passed on unchanged.
     */
    public static function unavailable(string $url, int $status, ?string $retryAfter): self
    {
        $retry = $retryAfter === null ? '' : " Retry-After: {$retryAfter}.";

        return new self("Could not fetch {$url}: the origin answered {$status} and no cached copy exists.{$retry}");
    }

    public static function unexpectedStatus(string $url, int $status): self
    {
        return new self("Could not fetch {$url}: expected status 200, got {$status}.");
    }

    public static function tooLarge(string $url, int $limitBytes): self
    {
        return new self("Could not fetch {$url}: the body exceeds the {$limitBytes}-byte cap.");
    }

    public static function notUtf8(string $url): self
    {
        return new self("Could not fetch {$url}: the body is not valid UTF-8.");
    }
}
