<?php

declare(strict_types=1);

namespace Kinetis\Broadcasting\Exception;

use RuntimeException;

final class BroadcastingException extends RuntimeException
{
    public static function unknownDriver(string $driver): self
    {
        return new self("Unknown BROADCAST_DRIVER \"{$driver}\". Supported: \"null\", \"pusher\", \"mercure\".");
    }
}
