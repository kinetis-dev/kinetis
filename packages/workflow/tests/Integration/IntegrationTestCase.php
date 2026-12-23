<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Tests\Integration;

use Kinetis\Persistence\Contract\MysqlLink;
use Kinetis\Persistence\Contract\PostgresLink;
use Kinetis\Queue\QueueInterface;
use Kinetis\Workflow\Tests\Fixtures\Effects;
use PHPUnit\Framework\TestCase;

/**
 * Workflows on a real database with the shipped stubs. Environment-gated;
 * see {@see Backend}.
 */
abstract class IntegrationTestCase extends TestCase
{
    /** @var list<MysqlLink|PostgresLink> */
    private array $links = [];

    /** @var list<Harness> */
    private array $harnesses = [];

    protected function tearDown(): void
    {
        foreach ($this->harnesses as $harness) {
            $harness->dispose();
        }

        foreach ($this->links as $link) {
            $link->close();
        }

        $this->harnesses = [];
        $this->links = [];
    }

    /**
     * @return iterable<string, array{'mysql'|'pgsql'}>
     */
    public static function dialects(): iterable
    {
        return Backend::dialects();
    }

    /**
     * A link on freshly migrated tables.
     *
     * @param 'mysql'|'pgsql' $dialect
     */
    protected function database(string $dialect): MysqlLink|PostgresLink
    {
        $link = $this->link($dialect);
        Backend::migrate($link);

        return $link;
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    protected function link(string $dialect): MysqlLink|PostgresLink
    {
        $link = Backend::link($dialect);
        $this->links[] = $link;

        return $link;
    }

    /**
     * @param array<string, class-string> $workflows
     */
    protected function harness(
        MysqlLink|PostgresLink $link,
        array $workflows,
        int $lease = 300,
        int $retryBaseDelaySeconds = 0,
        ?QueueInterface $queue = null,
        ?Effects $effects = null,
    ): Harness {
        $harness = new Harness($link, $workflows, $lease, $retryBaseDelaySeconds, $queue, $effects);
        $this->harnesses[] = $harness;

        return $harness;
    }

    protected static function assertNoErrors(Harness $harness): void
    {
        self::assertSame([], $harness->errors->getArrayCopy(), 'no job failed');
    }
}
