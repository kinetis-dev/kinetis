<?php

declare(strict_types=1);

namespace Kinetis\AmphpAdapter;

/**
 * The supervisor's view of its server processes for dispatch: which slots
 * wait in `accept()` for a connection and how many connections each one
 * holds open. A new connection goes to the waiting slot that holds the
 * fewest, the lowest slot on a tie.
 *
 * A slot waits from its want until it is handed a connection, so it is
 * handed at most one connection per want. Its count rises with each
 * connection handed to it and falls with each close it reports, never
 * below zero. Once {@see stop()} is called no slot waits again, so no
 * connection goes to a process that is draining.
 *
 * @internal
 */
final class LeastConnections
{
    /** @var array<int, int> slot => connections it holds open */
    private array $open = [];

    /** @var array<int, true> slots waiting for a connection */
    private array $waiting = [];

    private bool $stopped = false;

    public function want(int $slot): void
    {
        if (!$this->stopped) {
            $this->waiting[$slot] = true;
        }
    }

    public function closed(int $slot): void
    {
        $this->open[$slot] = max(0, ($this->open[$slot] ?? 0) - 1);
    }

    public function hasWaiting(): bool
    {
        return $this->waiting !== [];
    }

    /**
     * The waiting slots, fewest open connections first, lower slot first
     * on a tie.
     *
     * @return list<int>
     */
    public function candidates(): array
    {
        $slots = array_keys($this->waiting);
        usort($slots, fn (int $a, int $b): int => [$this->open[$a] ?? 0, $a] <=> [$this->open[$b] ?? 0, $b]);

        return $slots;
    }

    public function dispatched(int $slot): void
    {
        unset($this->waiting[$slot]);
        $this->open[$slot] = ($this->open[$slot] ?? 0) + 1;
    }

    /**
     * Forgets $slot's process: it no longer waits and holds nothing.
     */
    public function remove(int $slot): void
    {
        unset($this->waiting[$slot], $this->open[$slot]);
    }

    public function stop(): void
    {
        $this->stopped = true;
        $this->waiting = [];
    }
}
