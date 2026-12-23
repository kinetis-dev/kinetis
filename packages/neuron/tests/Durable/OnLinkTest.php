<?php

declare(strict_types=1);

namespace Kinetis\Neuron\Tests\Durable;

use InvalidArgumentException;
use Kinetis\Neuron\Durable\AgentRuns;
use Kinetis\Neuron\Durable\AllowListSerializer;
use Kinetis\Neuron\Durable\SqlMessageStore;
use Kinetis\Neuron\Tests\Fixtures\Durable\DurableHarness;
use Kinetis\Neuron\Tests\Fixtures\Durable\ForkingAgent;
use Kinetis\Neuron\Tests\Fixtures\Durable\LeftEvent;
use Kinetis\Persistence\Contract\MysqlLink;
use Kinetis\Queue\QueueInterface;
use NeuronAI\Chat\Messages\UserMessage;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * AgentRuns::onLink() builds a working AgentRuns on the link it is given,
 * with one serializer for the records and the conversations.
 */
final class OnLinkTest extends DurableTestCase
{
    protected static function providerPort(): int
    {
        return 18715;
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_runs_built_on_a_link_complete_a_run_and_share_one_serializer(string $dialect): void
    {
        $this->boot($dialect);
        $link = $this->link ?? self::fail('no link');
        $allowed = DurableHarness::ALLOWED;
        $this->runs = AgentRuns::onLink($link, $this->queue, allowedClasses: $allowed, leaseSeconds: 7);

        $this->runs->start(ForkingAgent::class, 'linked', ['question' => 'research']);
        self::assertSame(1, $this->work(), 'the records decode the application\'s start event');
        self::assertNull($this->runs->inspect('linked'));
        self::assertSame(1, $this->harness()->effects());
        self::assertSame(7, (new \ReflectionProperty(AgentRuns::class, 'leaseSeconds'))->getValue($this->runs));

        // A message carrying an application object decodes only with the allow list.
        new SqlMessageStore($link, new AllowListSerializer($allowed))->append(
            $this->runs->workflowId('linked'),
            new UserMessage('with metadata')->addMetadata('event', new LeftEvent()),
        );
        $conversation = $this->runs->conversation('linked');
        self::assertCount(5, $conversation);
        self::assertInstanceOf(LeftEvent::class, end($conversation)->getMetadata('event'));
        self::assertSame(
            $this->texts($this->messages->loadAll($this->runs->workflowId('linked'))),
            $this->texts($conversation),
            'the conversation is the one stored on the link',
        );
    }

    public function test_an_invalid_lease_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        AgentRuns::onLink($this->createStub(MysqlLink::class), $this->createStub(QueueInterface::class), leaseSeconds: 0);
    }

    /**
     * @param list<\NeuronAI\Chat\Messages\Message> $messages
     * @return list<string>
     */
    private function texts(array $messages): array
    {
        return array_map(static fn ($message): string => (string) $message->getContent(), $messages);
    }
}
