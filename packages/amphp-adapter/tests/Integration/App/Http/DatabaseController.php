<?php

declare(strict_types=1);

namespace Kinetis\AmphpAdapter\Tests\Integration\App\Http;

use Kinetis\Async\Timer;
use Kinetis\Http\Attributes\Get;
use Kinetis\Persistence\Contract\MysqlLink;
use Psr\Http\Message\ServerRequestInterface;

use function Kinetis\Async\concurrently;

/**
 * One request's database work while others run: a transaction on the
 * request's Fiber that writes its own tag, suspends between writes and
 * reads its own rows back, then two concurrent reads on pooled
 * connections of their own.
 */
final readonly class DatabaseController
{
    public function __construct(
        private MysqlLink $db,
    ) {}

    /**
     * @return array<string, mixed>
     */
    #[Get('/db')]
    public function work(ServerRequestInterface $request): array
    {
        $tag = (string) ($request->getQueryParams()['tag'] ?? '');
        $rows = (int) ($request->getQueryParams()['rows'] ?? 3);
        $rollback = ($request->getQueryParams()['rollback'] ?? '') === '1';

        $transaction = $this->db->beginTransaction();

        for ($i = 1; $i <= $rows; $i++) {
            $transaction->execute('INSERT INTO amphp_r11 (tag, n) VALUES (?, ?)', [$tag, $i]);
            Timer::delay(0.01);
        }

        $seenInTransaction = (int) ($transaction->execute('SELECT COUNT(*) AS c FROM amphp_r11 WHERE tag = ?', [$tag])->fetchRow()['c'] ?? -1);
        $rollback ? $transaction->rollback() : $transaction->commit();

        [$echo, $sleep] = concurrently([
            fn (): mixed => $this->db->execute('SELECT ? AS tag', [$tag])->fetchRow()['tag'] ?? null,
            fn (): mixed => $this->db->query('SELECT SLEEP(0.05) AS s')->fetchRow()['s'] ?? null,
        ]);

        $committed = (int) ($this->db->execute('SELECT COUNT(*) AS c FROM amphp_r11 WHERE tag = ?', [$tag])->fetchRow()['c'] ?? -1);

        return [
            'tag' => $tag,
            'seenInTransaction' => $seenInTransaction,
            'committed' => $committed,
            'concurrentEcho' => $echo,
            'concurrentSleep' => $sleep,
            'pid' => getmypid(),
        ];
    }

    /**
     * Writes `?tag=` inside a transaction, suspends, and throws with the
     * transaction still open.
     */
    #[Get('/db/throw')]
    public function throwInTransaction(ServerRequestInterface $request): never
    {
        $transaction = $this->db->beginTransaction();
        $transaction->execute('INSERT INTO amphp_r11 (tag, n) VALUES (?, ?)', [(string) ($request->getQueryParams()['tag'] ?? ''), 1]);
        Timer::delay(0.01);

        throw new \RuntimeException('failed with a transaction open');
    }
}
