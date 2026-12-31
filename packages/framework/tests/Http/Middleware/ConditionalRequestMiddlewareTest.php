<?php

declare(strict_types=1);

namespace Kinetis\Tests\Http\Middleware;

use Kinetis\Container\AppScope;
use Kinetis\Http\CallableRequestHandler;
use Kinetis\Http\Kernel;
use Kinetis\Http\Middleware\ConditionalRequestMiddleware;
use Kinetis\Http\Responses\PlainTextResponse;
use Kinetis\Http\Routing\Router;
use Kinetis\Http\StreamedResponse;
use Kinetis\Runtime\StreamableResponseInterface;
use Kinetis\Tests\Http\Fixtures\UserController;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

final class ConditionalRequestMiddlewareTest extends TestCase
{
    private const string BODY = 'hello world';

    private const string LAST_MODIFIED = 'Wed, 21 Oct 2026 07:28:00 GMT';

    /**
     * @param array<string, string> $requestHeaders
     */
    private static function process(ResponseInterface $response, array $requestHeaders = [], string $method = 'GET'): ResponseInterface
    {
        return (new ConditionalRequestMiddleware())->process(
            new ServerRequest($method, '/page', $requestHeaders),
            new CallableRequestHandler(static fn (): ResponseInterface => $response),
        );
    }

    /**
     * @param array<string, string> $headers
     */
    private static function page(array $headers = []): ResponseInterface
    {
        return PlainTextResponse::create(self::BODY, 200, $headers);
    }

    private static function generatedTag(): string
    {
        return 'W/"' . hash('xxh128', self::BODY) . '"';
    }

    private static function assertNotModified(ResponseInterface $response): void
    {
        self::assertSame(304, $response->getStatusCode());
        self::assertSame('', (string) $response->getBody());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function conditionalMethods(): iterable
    {
        yield 'GET' => ['GET'];
        yield 'HEAD' => ['HEAD'];
        yield 'QUERY' => ['QUERY'];
    }

    #[DataProvider('conditionalMethods')]
    public function test_a_200_without_a_validator_gets_a_weak_etag_of_its_body(string $method): void
    {
        $response = self::process(self::page(), method: $method);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(self::generatedTag(), $response->getHeaderLine('ETag'));
        self::assertSame(self::BODY, (string) $response->getBody());
    }

    public function test_a_body_not_held_by_a_buffered_response_is_hashed_from_its_stream(): void
    {
        $response = self::process(new Response(200, [], self::BODY));

        self::assertSame(self::generatedTag(), $response->getHeaderLine('ETag'));
    }

    public function test_a_matching_if_none_match_is_a_304(): void
    {
        self::assertNotModified(self::process(self::page(), ['If-None-Match' => self::generatedTag()]));
    }

    /**
     * Weak comparison: the weakness indicator on either side does not
     * stop a match, and any tag in the list can match.
     */
    public function test_if_none_match_compares_weakly_across_a_list(): void
    {
        $opaque = '"' . hash('xxh128', self::BODY) . '"';

        self::assertNotModified(self::process(self::page(), ['If-None-Match' => $opaque]));
        self::assertNotModified(self::process(self::page(), ['If-None-Match' => '"other", ' . $opaque . ', W/"more"']));
        self::assertNotModified(self::process(self::page(['ETag' => '"v1"']), ['If-None-Match' => 'W/"v1"']));
        self::assertNotModified(self::process(self::page(['ETag' => '"a,b"']), ['If-None-Match' => '"x", "a,b"']));
    }

    public function test_if_none_match_star_is_a_304(): void
    {
        self::assertNotModified(self::process(self::page(), ['If-None-Match' => '*']));
    }

    public function test_a_non_matching_if_none_match_is_the_200(): void
    {
        $response = self::process(self::page(), ['If-None-Match' => '"other", W/"stale"']);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(self::BODY, (string) $response->getBody());
    }

    /**
     * The 304 drops only what describes the body it no longer carries;
     * a cookie, the rate-limit state and the caching headers stay.
     */
    public function test_a_304_drops_the_body_content_type_and_length_and_keeps_every_other_header(): void
    {
        $page = self::page([
            'Content-Length' => '11',
            'Cache-Control' => 'private, max-age=60',
            'Vary' => 'Cookie',
            'X-RateLimit-Remaining' => '9',
        ])->withAddedHeader('Set-Cookie', 'session=abc; Path=/; HttpOnly');

        $response = self::process($page, ['If-None-Match' => self::generatedTag()]);

        self::assertNotModified($response);
        self::assertFalse($response->hasHeader('Content-Type'));
        self::assertFalse($response->hasHeader('Content-Length'));
        self::assertSame(['session=abc; Path=/; HttpOnly'], $response->getHeader('Set-Cookie'));
        self::assertSame('private, max-age=60', $response->getHeaderLine('Cache-Control'));
        self::assertSame('Cookie', $response->getHeaderLine('Vary'));
        self::assertSame('9', $response->getHeaderLine('X-RateLimit-Remaining'));
        self::assertSame(self::generatedTag(), $response->getHeaderLine('ETag'));
    }

    public function test_a_validator_the_handler_set_is_kept(): void
    {
        $tagged = self::process(self::page(['ETag' => '"v1"']));
        $dated = self::process(self::page(['Last-Modified' => self::LAST_MODIFIED]));

        self::assertSame('"v1"', $tagged->getHeaderLine('ETag'));
        self::assertFalse($dated->hasHeader('ETag'));
        self::assertSame(self::LAST_MODIFIED, $dated->getHeaderLine('Last-Modified'));
    }

    public function test_if_modified_since_at_or_after_last_modified_is_a_304(): void
    {
        $page = self::page(['Last-Modified' => self::LAST_MODIFIED]);

        self::assertNotModified(self::process($page, ['If-Modified-Since' => self::LAST_MODIFIED]));
        self::assertNotModified(self::process($page, ['If-Modified-Since' => 'Thu, 22 Oct 2026 07:28:00 GMT']));
        self::assertSame(200, self::process($page, ['If-Modified-Since' => 'Tue, 20 Oct 2026 07:28:00 GMT'])->getStatusCode());
    }

    public function test_a_date_that_is_not_an_imf_fixdate_is_ignored(): void
    {
        $page = self::page(['Last-Modified' => self::LAST_MODIFIED]);

        foreach (['Wednesday, 21-Oct-26 07:28:00 GMT', 'Wed, 21 Oct 2026 07:28:00 +0000', 'Thu, 21 Oct 2026 07:28:00 GMT', 'yesterday'] as $since) {
            self::assertSame(200, self::process($page, ['If-Modified-Since' => $since])->getStatusCode(), $since);
        }

        $undated = self::page(['Last-Modified' => 'not a date']);
        self::assertSame(200, self::process($undated, ['If-Modified-Since' => self::LAST_MODIFIED])->getStatusCode());
    }

    /**
     * A client sending both is asked about the entity tag alone: a date
     * that would match does not turn a failed tag match into a 304.
     */
    public function test_if_none_match_takes_precedence_over_if_modified_since(): void
    {
        $page = self::page(['ETag' => '"v2"', 'Last-Modified' => self::LAST_MODIFIED]);

        $response = self::process($page, ['If-None-Match' => '"v1"', 'If-Modified-Since' => self::LAST_MODIFIED]);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(self::BODY, (string) $response->getBody());
    }

    public function test_a_status_other_than_200_is_left_alone(): void
    {
        foreach ([201, 404, 500] as $status) {
            $response = self::process(PlainTextResponse::create(self::BODY, $status), ['If-None-Match' => '*']);

            self::assertSame($status, $response->getStatusCode());
            self::assertFalse($response->hasHeader('ETag'), (string) $status);
        }
    }

    public function test_another_method_is_left_alone(): void
    {
        $response = self::process(self::page(), ['If-None-Match' => '*'], 'POST');

        self::assertSame(200, $response->getStatusCode());
        self::assertFalse($response->hasHeader('ETag'));
    }

    public function test_a_stream_is_left_alone(): void
    {
        $stream = new StreamedResponse(new Response(200), static function (): void {});
        $response = self::process($stream, ['If-None-Match' => '*']);

        self::assertInstanceOf(StreamableResponseInterface::class, $response);
        self::assertSame(200, $response->getStatusCode());
        self::assertFalse($response->hasHeader('ETag'));
    }

    /**
     * Registered globally, the middleware hashes the body HEAD drops
     * later, so HEAD carries the GET entity tag and revalidates with it.
     */
    public function test_through_the_kernel_head_carries_the_get_etag(): void
    {
        $app = new AppScope();
        $app->middleware(ConditionalRequestMiddleware::class);
        $app->boot();
        $router = new Router();
        $router->register(UserController::class);
        $kernel = new Kernel($app, $router);

        $get = $kernel->handle(new ServerRequest('GET', '/users/7'));
        $head = $kernel->handle(new ServerRequest('HEAD', '/users/7'));
        $etag = $get->getHeaderLine('ETag');

        self::assertSame('W/"' . hash('xxh128', (string) $get->getBody()) . '"', $etag);
        self::assertSame($etag, $head->getHeaderLine('ETag'));
        self::assertSame(304, $kernel->handle(new ServerRequest('HEAD', '/users/7', ['If-None-Match' => $etag]))->getStatusCode());
        self::assertSame(304, $kernel->handle(new ServerRequest('GET', '/users/7', ['If-None-Match' => $etag]))->getStatusCode());
    }
}
