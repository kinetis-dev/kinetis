<?php

declare(strict_types=1);

namespace Kinetis\Neuron\Tests\Fixtures\Durable;

use Kinetis\Neuron\Durable\AllowListSerializer;
use Kinetis\Neuron\NeuronHttpClient;
use Kinetis\Neuron\Tests\Durable\Backend;
use Kinetis\Persistence\Contract\MysqlLink;
use Kinetis\Persistence\Contract\PostgresLink;
use Kinetis\RevoltHttpClient\Http;
use NeuronAI\Agent\Observability\MessageSaved;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\ToolCallMessage;
use NeuronAI\Chat\Messages\ToolResultMessage;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Providers\AIProviderInterface;
use NeuronAI\Providers\OpenAILike;
use Revolt\EventLoop;

/**
 * What the fixture agents share in one process: the database, the stub
 * provider, and the point at which a worker kills itself. Registered in
 * the worker's AppScope, so a job's agent receives it.
 */
final readonly class DurableHarness
{
    /** The kill points: after a history append, before its step commits; or inside the tool. */
    public const array KILL_POINTS = ['question', 'answer', 'tool-result', 'mid-tool'];

    public function __construct(
        public MysqlLink|PostgresLink|null $link,
        public string $providerBase,
        public string $model = 'tool',
        public ?string $killPoint = null,
    ) {}

    /** The fixture application's classes that runs and messages may carry. */
    public const array ALLOWED = [
        WaitStartEvent::class,
        ForkStartEvent::class,
        ResearchFork::class,
        LeftEvent::class,
        RightEvent::class,
    ];

    public static function serializer(): AllowListSerializer
    {
        return new AllowListSerializer(self::ALLOWED);
    }

    public static function migrate(MysqlLink|PostgresLink $link): void
    {
        Backend::migrate($link);
        $link->execute('DROP TABLE IF EXISTS durable_effects');
        $link->execute('CREATE TABLE durable_effects (note VARCHAR(255) NOT NULL)');
    }

    public function provider(): AIProviderInterface
    {
        return new OpenAILike(
            $this->providerBase,
            'test-key',
            $this->model,
            httpClient: new NeuronHttpClient(new Http()->withTimeout(10), $this->providerBase),
        );
    }

    public function effects(): int
    {
        return (int) $this->link?->execute('SELECT COUNT(*) AS n FROM durable_effects')->fetchRow()['n'];
    }

    /**
     * Without a database the effect is not recorded; the tool still runs.
     */
    public function recordEffect(string $note): int
    {
        $this->link?->execute('INSERT INTO durable_effects (note) VALUES (?)', [$note]);
        $this->killAt('mid-tool');

        return $this->effects();
    }

    public function onMessageSaved(MessageSaved $event): void
    {
        $message = $event->message;

        match (true) {
            $message instanceof ToolResultMessage => $this->killAt('tool-result'),
            $message instanceof UserMessage => $this->killAt('question'),
            $message instanceof AssistantMessage && !$message instanceof ToolCallMessage => $this->killAt('answer'),
            default => null,
        };
    }

    public static function pause(float $seconds): void
    {
        $suspension = EventLoop::getSuspension();
        EventLoop::delay($seconds, static fn () => $suspension->resume());
        $suspension->suspend();
    }

    private function killAt(string $point): void
    {
        if ($this->killPoint === $point) {
            posix_kill(getmypid(), SIGKILL);
            self::pause(5);
        }
    }
}
