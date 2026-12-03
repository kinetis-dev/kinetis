<?php

declare(strict_types=1);

namespace Kinetis\Broadcasting\Exception;

use RuntimeException;

final class BroadcastingException extends RuntimeException
{
    public static function unknownDriver(string $driver): self
    {
        return new self("Unknown BROADCAST_DRIVER \"{$driver}\". Supported: \"null\", \"pusher\", \"mercure\", \"centrifugo\".");
    }

    /**
     * The channel name is never echoed: it is caller data.
     */
    public static function invalidCentrifugoChannel(): self
    {
        return new self(
            'A Centrifugo broadcast channel must match the channel-name grammar and carry none of ":", "#", "$", '
                . '"/", "*", "&", which Centrifugo reserves.',
        );
    }

    /**
     * Centrifugo answered 200 with an `error` member: the publication
     * was refused, not accepted.
     */
    public static function centrifugoRefused(int $code, string $message): self
    {
        return new self("Centrifugo refused the publication: error {$code} \"{$message}\".", $code);
    }
}
