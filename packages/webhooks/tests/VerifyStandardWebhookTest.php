<?php

declare(strict_types=1);

namespace Kinetis\Webhooks\Tests;

use Kinetis\Webhooks\Http\VerifyStandardWebhook;
use Kinetis\Webhooks\Signature;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class VerifyStandardWebhookTest extends TestCase
{
    private static function middleware(): VerifyStandardWebhook
    {
        return new class extends VerifyStandardWebhook {
            protected function secrets(): array
            {
                return [SignatureTest::SECRET];
            }
        };
    }

    private static function handler(): RequestHandlerInterface
    {
        return new class implements RequestHandlerInterface {
            public ?string $body = null;

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->body = (string) $request->getBody();

                return new Response(204);
            }
        };
    }

    public function test_a_signed_request_reaches_the_handler_with_its_body(): void
    {
        $timestamp = time();
        $body = '{"type":"invoice.paid"}';
        $request = new ServerRequest('POST', 'https://app.test/hooks', [
            'webhook-id' => 'msg_1',
            'webhook-timestamp' => (string) $timestamp,
            'webhook-signature' => Signature::sign(Signature::key(SignatureTest::SECRET), 'msg_1', $timestamp, $body),
        ], $body);
        $handler = self::handler();

        $response = self::middleware()->process($request, $handler);

        self::assertSame(204, $response->getStatusCode());
        self::assertSame($body, $handler->body);
    }

    public function test_an_unsigned_request_is_answered_401_with_a_problem_document(): void
    {
        $handler = self::handler();

        $response = self::middleware()->process(new ServerRequest('POST', 'https://app.test/hooks', [], '{}'), $handler);

        self::assertNull($handler->body, 'the handler never ran');
        self::assertSame(401, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
        self::assertSame(
            ['type' => 'about:blank', 'title' => 'Unauthorized', 'status' => 401, 'detail' => 'The webhook-id, webhook-timestamp and webhook-signature headers are required.'],
            json_decode((string) $response->getBody(), true),
        );
    }
}
