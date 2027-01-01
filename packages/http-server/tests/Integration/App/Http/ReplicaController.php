<?php

declare(strict_types=1);

namespace Kinetis\HttpServer\Tests\Integration\App\Http;

use Kinetis\Async\Timer;
use Kinetis\Http\Attributes\Get;
use Kinetis\Persistence\Contract\MysqlLink;
use Kinetis\QueryBuilder\Query;

/**
 * Reads the marker row of whichever server each read reaches, twice with
 * a suspension in between, so requests overlap between the two reads.
 * /replica/write writes in between: a GET still, so both requests start
 * on their own read-replica link.
 */
final readonly class ReplicaController
{
    public function __construct(
        private MysqlLink $db,
    ) {}

    /** @return list<string> */
    #[Get('/replica')]
    public function read(): array
    {
        $first = $this->marker();
        Timer::delay(0.05);

        return [$first, $this->marker()];
    }

    /** @return list<string> */
    #[Get('/replica/write')]
    public function write(): array
    {
        $first = $this->marker();
        new Query($this->db)->table('http_server_replica_writes')->insert(['note' => 'written']);
        Timer::delay(0.05);

        return [$first, $this->marker()];
    }

    private function marker(): string
    {
        $row = new Query($this->db)->table('http_server_replica_markers')->select('server')->first();

        return (string) ($row['server'] ?? 'none');
    }
}
