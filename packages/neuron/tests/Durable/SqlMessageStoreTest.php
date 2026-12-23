<?php

declare(strict_types=1);

namespace Kinetis\Neuron\Tests\Durable;

use Kinetis\Neuron\Durable\AllowListSerializer;
use Kinetis\Neuron\Durable\SqlMessageStore;
use Kinetis\Persistence\Contract\MysqlLink;
use Kinetis\Persistence\Contract\PostgresLink;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Chat\Messages\ToolCallMessage;
use NeuronAI\Chat\Messages\Usage;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Exceptions\ChatHistoryException;
use NeuronAI\Tools\ToolCall;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Neuron's message store contract on real MySQL and Postgres.
 * Environment-gated; see {@see Backend}.
 */
final class SqlMessageStoreTest extends TestCase
{
    private MysqlLink|PostgresLink|null $link = null;

    protected function tearDown(): void
    {
        $this->link?->close();
        $this->link = null;
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_messages_come_back_equal_and_in_append_order(string $dialect): void
    {
        $store = $this->store($dialect);
        $call = new ToolCallMessage(null, [new ToolCall('effect', 'call_1', ['note' => "nul\x00byte"])]);
        $answer = new AssistantMessage('done ✓')->setUsage(new Usage(3, 4));
        $messages = [new UserMessage('first'), $call, $answer, new UserMessage('last')];

        foreach ($messages as $message) {
            $store->append('agent:t', $message);
        }

        self::assertEquals($messages, $store->loadActive('agent:t'));
        self::assertEquals($messages, $store->loadAll('agent:t'));
        self::assertSame([], $store->loadActive('agent:other'));
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_archiving_hides_the_oldest_from_the_active_context_only(string $dialect): void
    {
        $store = $this->store($dialect);
        $messages = $this->appendNumbered($store, 'agent:t', 5);

        $store->archive('agent:t', 2);
        self::assertSame(['m2', 'm3', 'm4'], $this->texts($store->loadActive('agent:t')));
        self::assertSame(['m0', 'm1', 'm2', 'm3', 'm4'], $this->texts($store->loadAll('agent:t')));

        $store->archive('agent:t', 0);
        $store->archive('agent:t', -1);
        self::assertCount(3, $store->loadActive('agent:t'));

        $store->archive('agent:t', 10);
        self::assertSame([], $store->loadActive('agent:t'));
        self::assertEquals($messages, $store->loadAll('agent:t'));
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_load_all_pages_back_from_a_cursor(string $dialect): void
    {
        $store = $this->store($dialect);
        $messages = $this->appendNumbered($store, 'agent:t', 6);

        self::assertSame(['m4', 'm5'], $this->texts($store->loadAll('agent:t', 2)));
        self::assertSame(['m2', 'm3'], $this->texts($store->loadAll('agent:t', 2, $messages[4]->getId())));
        self::assertSame(['m0', 'm1', 'm2'], $this->texts($store->loadAll('agent:t', null, $messages[3]->getId())));
        self::assertSame(['m0'], $this->texts($store->loadAll('agent:t', 5, $messages[1]->getId())));
        self::assertSame([], $store->loadAll('agent:t', 2, $messages[0]->getId()));
        self::assertSame([], $store->loadAll('agent:t', 2, 'msg_unknown'));
        self::assertSame([], $store->loadAll('agent:t', 0));
        self::assertSame([], $store->loadAll('agent:t', -3));
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_clear_removes_one_thread_archived_messages_included(string $dialect): void
    {
        $store = $this->store($dialect);
        $this->appendNumbered($store, 'agent:t', 3);
        $this->appendNumbered($store, 'agent:u', 2);
        $store->archive('agent:t', 1);

        $store->clear('agent:t');

        self::assertSame([], $store->loadAll('agent:t'));
        self::assertSame(['m0', 'm1'], $this->texts($store->loadAll('agent:u')));
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_threads_differing_in_one_byte_are_separate(string $dialect): void
    {
        $store = $this->store($dialect);

        foreach (['agent:Ünï', 'agent:ünï', 'agent:t1', 'agent:t2', 'agent:t1 '] as $thread) {
            $store->append($thread, new UserMessage($thread));
        }

        foreach (['agent:Ünï', 'agent:ünï', 'agent:t1', 'agent:t2', 'agent:t1 '] as $thread) {
            self::assertSame([$thread], $this->texts($store->loadAll($thread)));
        }
    }

    /**
     * A step that runs again after a crash appends what it wrote before
     * the crash once more; the thread keeps each message once, where it
     * first arrived.
     *
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_a_repeated_message_id_is_stored_once_in_its_first_position(string $dialect): void
    {
        $store = $this->store($dialect);
        $first = new UserMessage('first');
        $second = new AssistantMessage('second');
        $store->append('agent:t', $first);
        $store->append('agent:t', $second);

        $store->append('agent:t', $first);
        $store->append('agent:t', new UserMessage('rewritten')->setId($first->getId()));
        $store->append('agent:u', $first);

        self::assertSame(['first', 'second'], $this->texts($store->loadAll('agent:t')));
        self::assertSame(['first'], $this->texts($store->loadAll('agent:u')), 'the same ID in another thread is another message');

        $row = $this->link?->execute(
            "SELECT COUNT(*) AS n, MAX(seq) - MIN(seq) + 1 AS span FROM kinetis_neuron_messages WHERE thread_id = 'agent:t'",
        )->fetchRow() ?? [];
        self::assertSame(2, (int) $row['n']);
        self::assertSame(2, (int) $row['span'], 'the skipped appends were attempted after the stored rows');
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_a_message_naming_an_unlisted_class_is_refused_on_load(string $dialect): void
    {
        $this->store($dialect)->append('agent:t', new UserMessage('x')->addMetadata('extra', new UnlistedValue()));

        $this->expectException(\NeuronAI\Exceptions\PersistenceException::class);
        $this->expectExceptionMessage(UnlistedValue::class);
        new SqlMessageStore($this->link ?? throw new \LogicException(), new AllowListSerializer())->loadAll('agent:t');
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_identifiers_past_the_columns_fail_loudly(string $dialect): void
    {
        $store = $this->store($dialect);

        try {
            $store->append(str_repeat('t', 256), new UserMessage('x'));
            self::fail('a 256-character thread ID must be refused');
        } catch (ChatHistoryException) {
        }

        $this->expectException(ChatHistoryException::class);
        $store->append('agent:t', new UserMessage('x')->setId(str_repeat('i', 256)));
    }

    /**
     * @return iterable<string, array{'mysql'|'pgsql'}>
     */
    public static function dialects(): iterable
    {
        return Backend::dialects();
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    private function store(string $dialect): SqlMessageStore
    {
        $this->link = Backend::link($dialect);
        Backend::migrate($this->link);

        return new SqlMessageStore($this->link, new AllowListSerializer([UnlistedValue::class]));
    }

    /**
     * @return list<Message>
     */
    private function appendNumbered(SqlMessageStore $store, string $thread, int $count): array
    {
        $messages = [];
        for ($i = 0; $i < $count; $i++) {
            $store->append($thread, $messages[] = new UserMessage("m{$i}"));
        }

        return $messages;
    }

    /**
     * @param list<Message> $messages
     * @return list<string>
     */
    private function texts(array $messages): array
    {
        return array_map(static fn (Message $message): string => (string) $message->getContent(), $messages);
    }
}

final class UnlistedValue
{
    public string $value = 'v';
}
