<?php

declare(strict_types=1);

namespace Kinetis\Http;

use InvalidArgumentException;

/**
 * One Server-Sent Event, encoded in the WHATWG `text/event-stream` format
 * by {@see encode()}. {@see EventStream} writes a sequence of them.
 *
 * $data may hold any text: each of its lines, split on CRLF, CR or LF,
 * becomes its own `data:` field, and the client joins them back with LF.
 * $event, $id and $comment are single-line fields, so a CR or LF in one
 * is rejected here rather than letting it start a field of its own; an
 * $id also rejects NUL, which a client ignores the whole field for.
 * $retry is the reconnection delay in milliseconds.
 */
final readonly class ServerEvent
{
    public function __construct(
        public string $data,
        public ?string $event = null,
        public ?string $id = null,
        public ?int $retry = null,
        public ?string $comment = null,
    ) {
        foreach (['event' => $event, 'id' => $id, 'comment' => $comment] as $field => $value) {
            if ($value !== null && \strpbrk($value, "\r\n") !== false) {
                throw new InvalidArgumentException("A server event's {$field} must not contain CR or LF.");
            }
        }

        if ($id !== null && \str_contains($id, "\0")) {
            throw new InvalidArgumentException("A server event's id must not contain NUL.");
        }

        if ($retry !== null && $retry < 0) {
            throw new InvalidArgumentException("A server event's retry must not be negative, got {$retry}.");
        }
    }

    /**
     * The event as one frame: its fields, then the blank line that
     * dispatches it.
     */
    public function encode(): string
    {
        $frame = '';

        if ($this->comment !== null) {
            $frame .= ": {$this->comment}\n";
        }

        if ($this->event !== null) {
            $frame .= "event: {$this->event}\n";
        }

        if ($this->id !== null) {
            $frame .= "id: {$this->id}\n";
        }

        if ($this->retry !== null) {
            $frame .= "retry: {$this->retry}\n";
        }

        $lines = \preg_split('/\r\n|\r|\n/', $this->data);

        foreach ($lines === false ? [$this->data] : $lines as $line) {
            $frame .= "data: {$line}\n";
        }

        return $frame . "\n";
    }
}
