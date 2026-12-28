<?php

declare(strict_types=1);

namespace Kinetis\Webhooks\Http;

use Kinetis\Webhooks\Exception\InvalidWebhookSignature;
use Kinetis\Webhooks\StandardWebhookVerifier;
use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Route middleware that admits only a request carrying a valid Standard
 * Webhooks signature, answering anything else with a 401 RFC 9457
 * problem document before the handler runs.
 *
 * `#[Middleware(...)]` carries only a class name, so each sender is a
 * thin subclass returning its secrets, which its constructor can read
 * from configuration:
 *
 *     final class VerifyBillingWebhook extends VerifyStandardWebhook
 *     {
 *         public function __construct(private Config $config) {}
 *
 *         protected function secrets(): array
 *         {
 *             return [$this->config->required('BILLING_WEBHOOK_SECRET')];
 *         }
 *     }
 *
 * The timestamp tolerance is StandardWebhookVerifier's default, five
 * minutes. Holds no request state.
 */
abstract class VerifyStandardWebhook implements MiddlewareInterface
{
    /**
     * The sender's `whsec_` secrets; a request signed with any of them
     * is admitted, so a rotation lists the old and the new secret.
     *
     * @return list<string>
     */
    abstract protected function secrets(): array;

    #[\Override]
    final public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        try {
            new StandardWebhookVerifier($this->secrets())->verify($request);
        } catch (InvalidWebhookSignature $e) {
            return new Response(
                status: 401,
                headers: ['Content-Type' => 'application/problem+json'],
                body: json_encode([
                    'type' => 'about:blank',
                    'title' => 'Unauthorized',
                    'status' => 401,
                    'detail' => $e->getMessage(),
                ], JSON_THROW_ON_ERROR),
            );
        }

        return $handler->handle($request);
    }
}
