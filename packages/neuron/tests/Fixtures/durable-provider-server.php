<?php

declare(strict_types=1);

/**
 * A scripted OpenAI-compatible provider for the durable-run tests, served
 * by `php -S`. `POST /v1/chat/completions` appends the request body as
 * one line to the file named by DURABLE_PROVIDER_LOG, then answers by
 * model:
 *
 * - `answer`: a text answer naming how many messages it received.
 * - `tool`: a call to the `effect` tool, unless the last message is a
 *   tool result, which it answers with text quoting that result.
 * - `fail`: a 500 error.
 */

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$body = (string) file_get_contents('php://input');

if ($path !== '/v1/chat/completions') {
    http_response_code(404);

    return;
}

$log = getenv('DURABLE_PROVIDER_LOG');
if (is_string($log) && $log !== '') {
    file_put_contents($log, str_replace("\n", ' ', $body) . "\n", FILE_APPEND | LOCK_EX);
}

$payload = json_decode($body, true);
$messages = is_array($payload['messages'] ?? null) ? $payload['messages'] : [];
$last = $messages === [] ? [] : $messages[array_key_last($messages)];
$count = count($messages);

if (($payload['model'] ?? null) === 'fail') {
    http_response_code(500);
    echo json_encode(['error' => ['message' => 'scripted failure']]);

    return;
}

if (($payload['model'] ?? null) === 'tool' && ($last['role'] ?? null) !== 'tool') {
    $message = [
        'role' => 'assistant',
        'content' => null,
        'tool_calls' => [[
            'id' => "call_{$count}",
            'type' => 'function',
            'function' => ['name' => 'effect', 'arguments' => json_encode(['note' => "after {$count}"])],
        ]],
    ];
    $finish = 'tool_calls';
} else {
    $content = $last['content'] ?? '';
    $quoted = ($last['role'] ?? null) === 'tool' ? ': ' . (is_string($content) ? $content : json_encode($content)) : '';
    $message = ['role' => 'assistant', 'content' => "answer after {$count} messages{$quoted}"];
    $finish = 'stop';
}

header('Content-Type: application/json');
echo json_encode([
    'id' => "chatcmpl-{$count}",
    'object' => 'chat.completion',
    'created' => time(),
    'model' => $payload['model'] ?? 'answer',
    'choices' => [['index' => 0, 'message' => $message, 'finish_reason' => $finish]],
    'usage' => ['prompt_tokens' => $count, 'completion_tokens' => 1, 'total_tokens' => $count + 1],
]);
