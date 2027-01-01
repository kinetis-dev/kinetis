<?php

declare(strict_types=1);

namespace Kinetis\DatabaseBridge\Tests\Fixtures\Replicas;

use Kinetis\Container\RequestScope;
use Kinetis\Http\Attributes\Get;
use Kinetis\Http\Attributes\Post;
use Kinetis\Http\Attributes\QueryMethod;
use Kinetis\Orm\EntityManager;
use Kinetis\Orm\OrmFactory;
use Kinetis\Persistence\Contract\MysqlLink;
use Kinetis\Persistence\Contract\PostgresLink;
use Kinetis\QueryBuilder\Query;

/**
 * Reads the marker row of whichever server each read reaches, through the
 * request's own "db.default": `primary` on the primary, `replica` on a
 * replica.
 */
final readonly class MarkerController
{
    public function __construct(
        private RequestScope $scope,
    ) {}

    /** @return array{read: string} */
    #[Get('/marker')]
    #[Post('/marker')]
    #[QueryMethod('/marker')]
    public function read(): array
    {
        return ['read' => $this->marker()];
    }

    /**
     * Writes through the query builder, then reads.
     *
     * @return array{before: string, after: string}
     */
    #[Get('/marker/after-write')]
    public function afterWrite(): array
    {
        $before = $this->marker();
        new Query($this->link())->table('replica_writes')->insert(['note' => 'written']);

        return ['before' => $before, 'after' => $this->marker()];
    }

    /**
     * A raw SELECT, which the link cannot tell from a write, then a
     * query-builder read.
     *
     * @return array{raw: string, after: string}
     */
    #[Get('/marker/raw')]
    public function raw(): array
    {
        $row = $this->link()->query('SELECT server FROM replica_markers')->fetchRow();

        return ['raw' => (string) ($row['server'] ?? 'none'), 'after' => $this->marker()];
    }

    /** @return array{entity: string} */
    #[Get('/marker/entity')]
    public function entity(EntityManager $entities): array
    {
        return ['entity' => $entities->repository(Marker::class)->findOrFail(1)->server];
    }

    /**
     * Writes in an ORM session, then reads the row back through the
     * request's manager.
     *
     * @return array{write: string, after: string}
     */
    #[Get('/marker/session')]
    public function afterSession(OrmFactory $orm, EntityManager $entities): array
    {
        $id = $orm->transaction(static fn (EntityManager $session): int|string|null => $session->builder()->table('replica_writes')->insertGetId(['note' => 'in-session']));

        return [
            'write' => $entities->repository(ReplicaWrite::class)->find((int) $id)?->note ?? 'missing',
            'after' => $this->marker(),
        ];
    }

    private function marker(): string
    {
        $row = new Query($this->link())->table('replica_markers')->select('server')->first();

        return (string) ($row['server'] ?? 'none');
    }

    private function link(): MysqlLink|PostgresLink
    {
        /** @var MysqlLink|PostgresLink */
        return $this->scope->get('db.default');
    }
}
