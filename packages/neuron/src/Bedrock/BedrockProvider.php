<?php

declare(strict_types=1);

namespace Kinetis\Neuron\Bedrock;

use Generator;
use JsonException;
use Kinetis\AwsSigV4\SigV4SigningClient;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\ContentBlocks\ReasoningContent;
use NeuronAI\Chat\Messages\ContentBlocks\TextContent;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Chat\Messages\Stream\Chunks\ReasoningChunk;
use NeuronAI\Chat\Messages\Stream\Chunks\TextChunk;
use NeuronAI\Chat\Messages\Stream\Chunks\ToolArgumentChunk;
use NeuronAI\Chat\Messages\SystemMessage;
use NeuronAI\Chat\Messages\ToolCallMessage;
use NeuronAI\Chat\Messages\Usage;
use NeuronAI\Exceptions\ProviderException;
use NeuronAI\HttpClient\HttpClientInterface;
use NeuronAI\Providers\AIProviderInterface;
use NeuronAI\Providers\AWS\HandleStructured;
use NeuronAI\Providers\AWS\MessageMapper;
use NeuronAI\Providers\AWS\StreamState;
use NeuronAI\Providers\AWS\ToolMapper;
use NeuronAI\Providers\HandleWithTools;
use NeuronAI\Providers\ProviderResponse;
use NeuronAI\Tools\ToolCall;

/**
 * Amazon Bedrock's Converse and ConverseStream APIs as a Neuron provider,
 * sent through a {@see SigV4SigningClient} instead of the AWS SDK.
 *
 * The client's origin is the Bedrock Runtime endpoint,
 * `https://bedrock-runtime.{region}.amazonaws.com`, and its service is
 * `bedrock`; every request goes to that origin, once. The messages and
 * tools are mapped by Neuron's own Bedrock mappers, and the answer is
 * shaped as Neuron's `BedrockRuntime` shapes it.
 *
 * Every response byte, buffered or streamed, counts against
 * $maxResponseBytes. The deadline is the client's transport's.
 *
 * The provider holds the system prompt, the tools and a stream's state, so
 * it is built for one request.
 */
final class BedrockProvider implements AIProviderInterface
{
    use HandleWithTools;
    use HandleStructured;

    private const int MAX_CACHE_POINTS = 4;

    private const string JSON = 'application/json';

    private const string EVENT_STREAM = 'application/vnd.amazon.eventstream';

    private ?string $system = null;

    private readonly BedrockApi $api;

    private StreamState $streamState;

    /**
     * @param array<string, mixed> $inferenceConfig Converse's `inferenceConfig`, sent as given.
     */
    public function __construct(
        SigV4SigningClient $client,
        private readonly string $model,
        private readonly array $inferenceConfig = [],
        int $maxResponseBytes = 8 * 1024 * 1024,
    ) {
        $this->api = new BedrockApi($client, $maxResponseBytes);
    }

    #[\Override]
    public function getModel(): string
    {
        return $this->model;
    }

    #[\Override]
    public function systemPrompt(SystemMessage|string|null $prompt): AIProviderInterface
    {
        $this->system = $prompt instanceof SystemMessage ? $prompt->getContent() : $prompt;

        return $this;
    }

    /** Bedrock is reached through the signing client only. */
    #[\Override]
    public function setHttpClient(HttpClientInterface $client): AIProviderInterface
    {
        return $this;
    }

    /** @throws ProviderException */
    #[\Override]
    public function chat(Message ...$messages): ProviderResponse
    {
        $response = $this->api->post($this->model, 'converse', $this->body($messages), self::JSON);
        $result = $this->api->json($response);
        $usage = self::map($result['usage'] ?? null);
        $cacheRead = self::tokens($usage, 'cacheReadInputTokens');

        // Bedrock reports cache reads and writes apart from inputTokens: the whole prompt adds them back
        $usage = new Usage(
            self::tokens($usage, 'inputTokens') + $cacheRead + self::tokens($usage, 'cacheWriteInputTokens'),
            self::tokens($usage, 'outputTokens'),
            $cacheRead,
        );

        $output = self::map(self::map($result['output'] ?? null)['message'] ?? null);
        $message = $this->createResponseMessage(self::map($output['content'] ?? null));
        $message->setUsage($usage);
        $stopReason = $result['stopReason'] ?? null;
        $message->setStopReason(\is_string($stopReason) ? $stopReason : '');

        return new ProviderResponse(message: $message);
    }

    /**
     * The ConverseStream events, read and decoded as they arrive. Leaving
     * the generator early closes the response.
     *
     * @throws ProviderException
     */
    #[\Override]
    public function stream(Message ...$messages): Generator
    {
        $response = $this->api->post($this->model, 'converse-stream', $this->body($messages), self::EVENT_STREAM);
        $body = $response->getBody();

        try {
            $this->streamState = new StreamState();

            /** @var list<array{name: string, toolUseId: ?string, input: string}> $toolContents */
            $toolContents = [];
            $toolPositions = [];
            $redactedReasoning = [];
            $stopReason = null;
            $toolContent = null;

            foreach ($this->api->decoder($body)->events() as [$type, $payload]) {
                if ($type === 'metadata') {
                    $usage = self::map($payload['usage'] ?? null);
                    $cacheRead = self::tokens($usage, 'cacheReadInputTokens');
                    // Bedrock reports cache reads and writes apart from inputTokens: the whole prompt adds them back
                    $this->streamState->addInputTokens(
                        self::tokens($usage, 'inputTokens') + $cacheRead + self::tokens($usage, 'cacheWriteInputTokens'),
                    );
                    $this->streamState->addOutputTokens(self::tokens($usage, 'outputTokens'));
                    $this->streamState->addCachedInputTokens($cacheRead);
                }

                $reason = $type === 'messageStop' ? $payload['stopReason'] ?? null : null;

                if (\is_string($reason)) {
                    $stopReason = $reason;
                }

                $start = $type === 'contentBlockStart' ? self::map($payload['start'] ?? null) : [];

                if (isset($start['toolUse'])) {
                    $toolPositions[] = self::blockIndex($payload);
                    $toolUse = self::map($start['toolUse']);
                    $name = $toolUse['name'] ?? null;
                    $id = $toolUse['toolUseId'] ?? null;
                    $toolContent = [
                        'name' => \is_string($name) ? $name : throw self::malformed('tool name'),
                        'toolUseId' => \is_string($id) ? $id : null,
                        'input' => '',
                    ];
                    continue;
                }

                $delta = $type === 'contentBlockDelta' ? self::map($payload['delta'] ?? null) : [];
                $textChunk = $delta['text'] ?? null;

                if (\is_string($textChunk)) {
                    $this->streamState->updateContentBlock(
                        self::blockIndex($payload),
                        new TextContent($textChunk)
                    );
                    yield new TextChunk($this->streamState->messageId(), $textChunk);
                }

                if (isset($delta['reasoningContent'])) {
                    $reasoningContent = self::map($delta['reasoningContent']);
                    $contentBlockIndex = self::blockIndex($payload);
                    $reasoningText = $reasoningContent['text'] ?? null;

                    if (\is_string($reasoningText)) {
                        $this->streamState->updateContentBlock(
                            $contentBlockIndex,
                            new ReasoningContent($reasoningText)
                        );
                        if ($reasoningText !== '') {
                            yield new ReasoningChunk($this->streamState->messageId(), $reasoningText);
                        }
                    }

                    $redacted = $reasoningContent['redactedContent'] ?? null;

                    if (\is_string($redacted)) {
                        // A blob travels base64-encoded: the bytes are joined, then encoded once for history
                        $bytes = base64_decode($redacted, true);
                        $redactedReasoning[$contentBlockIndex] ??= '';
                        $redactedReasoning[$contentBlockIndex] .= $bytes !== false ? $bytes : throw self::malformed('redacted reasoning');
                    }

                    $signature = $reasoningContent['signature'] ?? null;

                    if (\is_string($signature)) {
                        $this->streamState->signReasoningContentBlock($contentBlockIndex, $signature);
                    }

                    continue;
                }

                if ($toolContent !== null && $type === 'contentBlockStop') {
                    $toolContents[] = $toolContent;
                    $toolContent = null;
                }

                if ($toolContent !== null && isset($delta['toolUse'])) {
                    $input = self::map($delta['toolUse'])['input'] ?? null;
                    $input = \is_string($input) ? $input : '';
                    $toolContent['input'] .= $input;

                    if ($input !== '') {
                        yield new ToolArgumentChunk(
                            $this->streamState->messageId(),
                            $toolContent['name'],
                            $input,
                            $toolContent['toolUseId'],
                        );
                    }
                }
            }
        } finally {
            $body->close();
        }

        if ($toolContent !== null) {
            $toolContents[] = $toolContent;
        }

        // messageStop carries the stop reason: without it the stream ended early
        if ($stopReason === null) {
            throw new ProviderException('The stream ended before the answer was complete.');
        }

        // Tool calls are built only for a tool_use stop: a call cut off by max_tokens has incomplete arguments
        if ($stopReason === 'tool_use' && $toolContents !== []) {
            $tools = array_map($this->createTool(...), $toolContents);
            $message = new ToolCallMessage($this->streamState->getContentBlocks(), $tools);
        } else {
            $message = new AssistantMessage($this->streamState->getContentBlocks());
        }

        if ($redactedReasoning !== []) {
            $message->addMetadata('aws_redacted_reasoning', array_map(base64_encode(...), $redactedReasoning));
        }
        if ($toolPositions !== []) {
            $message->addMetadata('aws_tool_positions', $toolPositions);
        }
        $message->setId($this->streamState->messageId())->setUsage($this->streamState->getUsage());

        $message->setStopReason($stopReason);

        return new ProviderResponse(message: $message);
    }

    /**
     * The Converse request body: Neuron's Bedrock payload without the model
     * ID, which travels in the path.
     *
     * @param array<Message> $messages
     *
     * @throws ProviderException
     */
    private function body(array $messages): string
    {
        $payload = $this->createPayLoad($messages);
        unset($payload['modelId']);
        $payload['messages'] = array_map(self::encodeMessageBlobs(...), $payload['messages']);

        try {
            return json_encode($payload, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new ProviderException('The Bedrock request could not be encoded as JSON.', previous: $e);
        }
    }

    /**
     * Neuron's BedrockRuntime payload, as its createPayLoad() builds it.
     *
     * @param array<Message> $messages
     *
     * @return array{modelId?: string, messages: list<array{role: string, content: list<array<mixed>>}>, system?: list<array{text: string}>, inferenceConfig?: array<string, mixed>, toolConfig?: array{tools: array<mixed>}}
     *
     * @throws ProviderException
     */
    private function createPayLoad(array $messages): array
    {
        /** @var list<array{role: string, content: list<array<mixed>>}> $mapped MessageMapper::map() gives each message its role and a list of blocks */
        $mapped = new MessageMapper()->map($messages);
        $payload = [
            'modelId' => $this->model,
            'messages' => $this->limitCachePoints($mapped),
        ];

        // An absent or empty text block is refused
        if ($this->system !== null && $this->system !== '') {
            $payload['system'] = [['text' => $this->system]];
        }

        if (\count($this->inferenceConfig) > 0) {
            $payload['inferenceConfig'] = $this->inferenceConfig;
        }

        $tools = new ToolMapper()->map($this->tools);

        if ($tools !== []) {
            $payload['toolConfig'] = ['tools' => $tools];
        }

        return $payload;
    }

    /**
     * Converse refuses a request with more cache points than it allows, and the
     * markers stored with a conversation add up over a long thread: the most
     * recent ones stay.
     *
     * @param list<array{role: string, content: list<array<mixed>>}> $messages
     *
     * @return list<array{role: string, content: list<array<mixed>>}>
     */
    private function limitCachePoints(array $messages): array
    {
        $slots = self::MAX_CACHE_POINTS;

        foreach (array_reverse($messages, true) as $index => $message) {
            $content = $message['content'];

            foreach (array_reverse($content, true) as $position => $block) {
                if (!isset($block['cachePoint'])) {
                    continue;
                }

                if ($slots > 0) {
                    $slots--;
                } else {
                    unset($content[$position]);
                }
            }

            $message['content'] = array_values($content);
            $messages[$index] = $message;
        }

        return $messages;
    }

    /**
     * Neuron's mapper hands the AWS SDK raw bytes for its blob members, and
     * the SDK base64-encodes them into the JSON body. Here the encoding is
     * this provider's: media `source.bytes`, in a message and in a tool
     * result, and `reasoningContent.redactedContent`.
     *
     * @param array{role: string, content: list<array<mixed>>} $message
     *
     * @return array{role: string, content: list<array<mixed>>}
     */
    private static function encodeMessageBlobs(array $message): array
    {
        $message['content'] = array_map(self::encodeBlockBlobs(...), $message['content']);

        return $message;
    }

    /**
     * @param array<mixed> $block
     *
     * @return array<mixed>
     */
    private static function encodeBlockBlobs(array $block): array
    {
        foreach (['image', 'document', 'video', 'audio'] as $media) {
            $member = $block[$media] ?? null;
            $source = \is_array($member) ? $member['source'] ?? null : null;

            if (\is_array($member) && \is_array($source) && isset($source['bytes']) && \is_string($source['bytes'])) {
                $source['bytes'] = base64_encode($source['bytes']);
                $member['source'] = $source;
                $block[$media] = $member;
            }
        }

        $reasoning = $block['reasoningContent'] ?? null;

        if (\is_array($reasoning) && isset($reasoning['redactedContent']) && \is_string($reasoning['redactedContent'])) {
            $reasoning['redactedContent'] = base64_encode($reasoning['redactedContent']);
            $block['reasoningContent'] = $reasoning;
        }

        $result = $block['toolResult'] ?? null;

        if (\is_array($result) && isset($result['content']) && \is_array($result['content'])) {
            $result['content'] = array_map(
                static fn (mixed $inner): mixed => \is_array($inner) ? self::encodeBlockBlobs($inner) : $inner,
                $result['content'],
            );
            $block['toolResult'] = $result;
        }

        return $block;
    }

    /**
     * Neuron's BedrockRuntime response shaping. A redacted reasoning block
     * arrives base64-encoded, the form history stores it in.
     *
     * @param array<mixed> $contents
     *
     * @throws ProviderException
     */
    private function createResponseMessage(array $contents): AssistantMessage
    {
        $blocks = [];
        $tools = [];
        $toolPositions = [];
        $redactedReasoning = [];

        foreach ($contents as $index => $content) {
            $content = self::map($content);
            $text = $content['text'] ?? null;

            if (\is_string($text)) {
                $blocks[] = new TextContent($text);
                continue;
            }

            $reasoning = self::map($content['reasoningContent'] ?? null);
            $reasoningText = self::map($reasoning['reasoningText'] ?? null);
            $thought = $reasoningText['text'] ?? null;

            if (\is_string($thought)) {
                $signature = $reasoningText['signature'] ?? null;
                $blocks[] = new ReasoningContent($thought, \is_string($signature) ? $signature : null);
            }

            if (isset($reasoning['redactedContent'])) {
                $redactedReasoning[$index] = $reasoning['redactedContent'];
            }

            if (isset($content['toolUse'])) {
                $toolUse = self::map($content['toolUse']);
                $name = $toolUse['name'] ?? null;
                $id = $toolUse['toolUseId'] ?? null;
                $input = $toolUse['input'] ?? null;
                $tools[] = $this->createTool([
                    'name' => \is_string($name) ? $name : throw self::malformed('tool name'),
                    'toolUseId' => \is_string($id) ? $id : null,
                    'input' => \is_array($input) || \is_string($input) ? $input : null,
                ]);
                $toolPositions[] = $index;
            }
        }

        $message = $tools === [] ? new AssistantMessage($blocks) : new ToolCallMessage($blocks, $tools);
        if ($redactedReasoning !== []) {
            $message->addMetadata('aws_redacted_reasoning', $redactedReasoning);
        }
        if ($toolPositions !== []) {
            $message->addMetadata('aws_tool_positions', $toolPositions);
        }

        return $message;
    }

    /**
     * @param array{name: string, toolUseId: ?string, input: array<mixed>|string|null} $toolUse
     *
     * @throws ProviderException
     */
    private function createTool(array $toolUse): ToolCall
    {
        return $this->newToolCall(
            $toolUse['name'],
            $toolUse['toolUseId'],
            // @phpstan-ignore argument.type (decoded JSON object keys are the argument names decodeToolArguments() passes an array through as)
            $this->decodeToolArguments($toolUse['name'], $toolUse['input']),
        );
    }

    /**
     * @return array<mixed>
     */
    private static function map(mixed $value): array
    {
        return \is_array($value) ? $value : [];
    }

    /**
     * @param array<mixed> $usage
     */
    private static function tokens(array $usage, string $key): int
    {
        $tokens = $usage[$key] ?? 0;

        return \is_int($tokens) ? $tokens : 0;
    }

    /**
     * @param array<mixed> $payload
     *
     * @throws ProviderException
     */
    private static function blockIndex(array $payload): int
    {
        $index = $payload['contentBlockIndex'] ?? null;

        return \is_int($index) ? $index : throw self::malformed('content block index');
    }

    private static function malformed(string $what): ProviderException
    {
        return new ProviderException("Bedrock answered without a valid {$what}.");
    }
}
