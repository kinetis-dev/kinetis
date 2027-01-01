<?php

declare(strict_types=1);

namespace Kinetis\Orm;

use Closure;
use Fiber;
use InvalidArgumentException;
use Kinetis\Orm\Exception\ClosedEntityManagerException;
use Kinetis\Orm\Exception\CrossFiberAccessException;
use Kinetis\Orm\Exception\MappingException;
use Kinetis\Persistence\Contract\MysqlLink;
use Kinetis\Persistence\Contract\PostgresLink;
use Throwable;

/**
 * One unit of work's EntityManagers: at most one per connection, opened
 * from the OrmFactoryRegistry the first time that connection is asked
 * for. Owned by the Fiber that created it, as every manager it opens is.
 * Each manager keeps its own link, identity map, unit of work and
 * transactions, so no flush or transaction spans two connections.
 *
 * A manager reads and writes through its factory's client, or, given a
 * $linkFor resolver, through the link that resolver returns for its
 * connection: the unit of work's own link, such as the read-replica link
 * kinetis/database-bridge binds for a safe HTTP request.
 *
 * Never shared between requests, jobs or concurrent Fibers: create one per
 * unit of work and close() it when that unit ends.
 */
final class EntityManagerRegistry
{
    /** @var Fiber<mixed, mixed, mixed, mixed>|null null is the main context */
    private readonly ?Fiber $owner;

    /** @var array<string, EntityManager> keyed by connection */
    private array $managers = [];

    private bool $closed = false;

    /**
     * @param (Closure(string): (MysqlLink|PostgresLink))|null $linkFor
     */
    private function __construct(
        private readonly OrmFactoryRegistry $factories,
        private readonly ?Closure $linkFor,
    ) {
        $this->owner = Fiber::getCurrent();
    }

    /**
     * A registry owned by the calling Fiber that has opened no manager yet.
     *
     * $linkFor, given a connection's name, returns the link that
     * connection's manager runs on, of its factory's dialect; called once
     * per connection, when its manager opens. Without it every manager runs
     * on its factory's client.
     *
     * @param (Closure(string): (MysqlLink|PostgresLink))|null $linkFor
     */
    public static function create(OrmFactoryRegistry $factories, ?Closure $linkFor = null): self
    {
        return new self($factories, $linkFor);
    }

    /**
     * The manager of $connection, opened on the first call.
     *
     * @throws ClosedEntityManagerException after close()
     * @throws CrossFiberAccessException from a Fiber other than the one that created this registry
     * @throws InvalidArgumentException when the OrmFactoryRegistry has no link for $connection
     */
    public function manager(string $connection): EntityManager
    {
        $this->assertUsable();

        return $this->open($connection);
    }

    /**
     * The manager of the connection $class lives on, opened on the first
     * call for that connection.
     *
     * @param class-string $class
     * @throws ClosedEntityManagerException after close()
     * @throws CrossFiberAccessException from a Fiber other than the one that created this registry
     * @throws MappingException when $class is not an entity in the metadata
     */
    public function managerFor(string $class): EntityManager
    {
        $this->assertUsable();

        return $this->open($this->factories->connectionFor($class));
    }

    /**
     * Closes every manager this registry opened, without flushing, and
     * refuses every later manager() and managerFor(). Idempotent, and
     * callable from any Fiber, so whoever ends the unit of work can run
     * it. Every manager is closed even when closing one throws; the first
     * failure is rethrown afterwards.
     */
    public function close(): void
    {
        $this->closed = true;
        $managers = $this->managers;
        $this->managers = [];
        $failure = null;

        foreach ($managers as $manager) {
            try {
                $manager->close();
            } catch (Throwable $e) {
                $failure ??= $e;
            }
        }

        if ($failure !== null) {
            throw $failure;
        }
    }

    private function open(string $connection): EntityManager
    {
        if (isset($this->managers[$connection])) {
            return $this->managers[$connection];
        }

        $factory = $this->factories->factory($connection);

        return $this->managers[$connection] = $this->linkFor === null
            ? $factory->open()
            : $factory->openOn(($this->linkFor)($connection));
    }

    /**
     * @throws ClosedEntityManagerException
     * @throws CrossFiberAccessException
     */
    private function assertUsable(): void
    {
        if ($this->closed) {
            throw ClosedEntityManagerException::registry();
        }

        if (Fiber::getCurrent() !== $this->owner) {
            throw CrossFiberAccessException::registry();
        }
    }
}
