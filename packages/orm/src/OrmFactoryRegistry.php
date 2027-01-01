<?php

declare(strict_types=1);

namespace Kinetis\Orm;

use InvalidArgumentException;
use Kinetis\Orm\Exception\MappingException;
use Kinetis\Orm\Metadata\MetadataRegistry;
use Kinetis\Persistence\Contract\MysqlLink;
use Kinetis\Persistence\Contract\PostgresLink;

/**
 * Request-neutral: one OrmFactory per connection, each over that
 * connection's link and the entities of one MetadataRegistry that live on
 * it. Like each factory it holds, it keeps no entity and no unit-of-work
 * state, so it can live for the whole process; EntityManagerRegistry
 * gives each unit of work its managers. A registry from on() runs on a
 * unit of work's own links and lives as long as they do.
 */
final readonly class OrmFactoryRegistry
{
    /**
     * @param array<string, OrmFactory> $factories keyed by connection
     */
    private function __construct(
        private MetadataRegistry $metadata,
        private array $factories,
    ) {}

    /**
     * Builds a factory for every connection in $links. Every connection
     * an entity of $metadata names needs its link; a link for a connection
     * no entity names gives a factory that maps none.
     *
     * @param array<string, MysqlLink|PostgresLink> $links each connection's client, keyed by the connection's name
     * @throws InvalidArgumentException when a connection of $metadata has no link, or a link is a transaction
     */
    public static function create(array $links, MetadataRegistry $metadata): self
    {
        foreach ($metadata->connections() as $connection) {
            if (!isset($links[$connection])) {
                throw new InvalidArgumentException(
                    "The entities on the \"{$connection}\" connection need its link, and none was given. Key that "
                    . "connection's MysqlLink or PostgresLink by \"{$connection}\".",
                );
            }
        }

        $factories = [];

        foreach ($links as $connection => $link) {
            // @phpstan-ignore cast.useless (PHP stores a numeric-string key such as "42" as an int)
            $factories[$connection] = OrmFactory::create($link, $metadata, (string) $connection);
        }

        return new self($metadata, $factories);
    }

    /**
     * @throws InvalidArgumentException when no link was given for $connection
     */
    public function factory(string $connection): OrmFactory
    {
        return $this->factories[$connection] ?? throw new InvalidArgumentException(
            "This OrmFactoryRegistry was given no link for the \"{$connection}\" connection.",
        );
    }

    /**
     * The factory of the connection $class lives on.
     *
     * @param class-string $class
     * @throws MappingException when $class is not an entity in the metadata
     */
    public function factoryFor(string $class): OrmFactory
    {
        return $this->factory($this->metadata->connectionFor($class));
    }

    /**
     * A registry whose factory for each connection in $links runs on that
     * link, derived with OrmFactory::on(): a unit of work's own links, such
     * as the read-replica links kinetis/database-bridge binds for a safe
     * HTTP request. Every other connection keeps this registry's factory.
     * The result belongs to whatever owns those links.
     *
     * @param array<string, MysqlLink|PostgresLink> $links keyed by connection
     * @throws InvalidArgumentException when this registry has no factory for
     *         a connection in $links, or OrmFactory::on() refuses its link
     */
    public function on(array $links): self
    {
        $factories = $this->factories;

        foreach ($links as $connection => $link) {
            // @phpstan-ignore cast.useless (PHP stores a numeric-string key such as "42" as an int)
            $factories[$connection] = $this->factory((string) $connection)->on($link);
        }

        return new self($this->metadata, $factories);
    }
}
