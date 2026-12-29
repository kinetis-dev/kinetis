<?php

declare(strict_types=1);

namespace Kinetis\Tests\Http\Middleware;

use InvalidArgumentException;
use Kinetis\Http\CallableRequestHandler;
use Kinetis\Http\Middleware\CrossOriginProtectionMiddleware;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

final class CrossOriginProtectionMiddlewareTest extends TestCase
{
    /**
     * @param array<string, string> $headers
     * @param list<string> $trusted
     */
    private static function process(
        string $method,
        array $headers,
        array $trusted = [],
        string $uri = 'https://app.example/submit',
    ): ResponseInterface {
        $middleware = new CrossOriginProtectionMiddleware($trusted);

        return $middleware->process(
            new ServerRequest($method, $uri, $headers),
            new CallableRequestHandler(static fn (): ResponseInterface => new Response(204)),
        );
    }

    private static function assertPassed(ResponseInterface $response): void
    {
        self::assertSame(204, $response->getStatusCode(), 'the request must reach the handler.');
    }

    private static function assertRejected(ResponseInterface $response): void
    {
        self::assertSame(403, $response->getStatusCode(), 'the request must be refused before the handler.');
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame('{"error":"Cross-origin request rejected."}', (string) $response->getBody());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function safeMethods(): iterable
    {
        yield 'GET' => ['GET'];
        yield 'HEAD' => ['HEAD'];
        yield 'OPTIONS' => ['OPTIONS'];
    }

    #[DataProvider('safeMethods')]
    public function test_a_safe_method_passes_even_cross_site(string $method): void
    {
        self::assertPassed(self::process($method, ['Sec-Fetch-Site' => 'cross-site', 'Origin' => 'https://evil.example']));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unsafeMethods(): iterable
    {
        yield 'POST' => ['POST'];
        yield 'PUT' => ['PUT'];
        yield 'PATCH' => ['PATCH'];
        yield 'DELETE' => ['DELETE'];
    }

    #[DataProvider('unsafeMethods')]
    public function test_an_unsafe_method_from_another_site_is_refused(string $method): void
    {
        self::assertRejected(self::process($method, ['Sec-Fetch-Site' => 'cross-site', 'Origin' => 'https://evil.example']));
    }

    public function test_sec_fetch_site_same_origin_passes(): void
    {
        self::assertPassed(self::process('POST', ['Sec-Fetch-Site' => 'same-origin', 'Origin' => 'https://app.example']));
    }

    public function test_sec_fetch_site_none_passes(): void
    {
        self::assertPassed(self::process('POST', ['Sec-Fetch-Site' => 'none']));
    }

    public function test_sec_fetch_site_same_site_is_refused(): void
    {
        self::assertRejected(self::process('POST', ['Sec-Fetch-Site' => 'same-site', 'Origin' => 'https://admin.app.example']));
    }

    public function test_an_unknown_sec_fetch_site_value_is_refused(): void
    {
        self::assertRejected(self::process('POST', ['Sec-Fetch-Site' => 'Same-Origin', 'Origin' => 'https://app.example']));
    }

    /**
     * Sec-Fetch-Site decides when present: an Origin equal to the
     * request's authority does not override `cross-site`.
     */
    public function test_sec_fetch_site_cross_site_is_refused_even_when_the_origin_matches_the_host(): void
    {
        self::assertRejected(self::process('POST', ['Sec-Fetch-Site' => 'cross-site', 'Origin' => 'https://app.example']));
    }

    public function test_sec_fetch_site_cross_site_from_a_trusted_origin_passes(): void
    {
        self::assertPassed(self::process(
            'POST',
            ['Sec-Fetch-Site' => 'cross-site', 'Origin' => 'https://partner.example'],
            ['https://partner.example'],
        ));
    }

    public function test_sec_fetch_site_same_site_from_a_trusted_origin_passes(): void
    {
        self::assertPassed(self::process(
            'POST',
            ['Sec-Fetch-Site' => 'same-site', 'Origin' => 'https://admin.app.example'],
            ['https://admin.app.example'],
        ));
    }

    public function test_sec_fetch_site_cross_site_without_an_origin_is_refused(): void
    {
        self::assertRejected(self::process('POST', ['Sec-Fetch-Site' => 'cross-site'], ['https://partner.example']));
    }

    public function test_no_sec_fetch_site_and_no_origin_passes(): void
    {
        self::assertPassed(self::process('POST', []));
    }

    public function test_an_origin_with_the_request_authority_passes(): void
    {
        self::assertPassed(self::process('POST', ['Origin' => 'https://app.example']));
    }

    /**
     * The authority alone is compared: behind a TLS-terminating proxy
     * the request URI can be `http` while the browser's Origin is not.
     */
    public function test_an_origin_with_another_scheme_and_the_request_authority_passes(): void
    {
        self::assertPassed(self::process('POST', ['Origin' => 'http://app.example:8080'], uri: 'https://app.example:8080/submit'));
    }

    public function test_an_origin_with_another_authority_is_refused(): void
    {
        self::assertRejected(self::process('POST', ['Origin' => 'https://evil.example']));
    }

    public function test_an_origin_with_another_port_is_refused(): void
    {
        self::assertRejected(self::process('POST', ['Origin' => 'https://app.example:8443']));
    }

    public function test_an_origin_with_another_authority_that_is_trusted_passes(): void
    {
        self::assertPassed(self::process('POST', ['Origin' => 'https://partner.example'], ['https://partner.example']));
    }

    public function test_origin_null_is_refused(): void
    {
        self::assertRejected(self::process('POST', ['Origin' => 'null']));
    }

    /**
     * Two empty authorities are not a match.
     */
    public function test_origin_null_against_a_request_without_an_authority_is_refused(): void
    {
        self::assertRejected(self::process('POST', ['Origin' => 'null'], uri: '/submit'));
    }

    /**
     * A request URI with no authority has nothing to compare against,
     * so an Origin is accepted only when trusted.
     */
    public function test_an_origin_against_a_request_without_an_authority_is_refused_unless_trusted(): void
    {
        self::assertRejected(self::process('POST', ['Origin' => 'https://app.example'], uri: '/submit'));
        self::assertPassed(self::process('POST', ['Origin' => 'https://app.example'], ['https://app.example'], uri: '/submit'));
    }

    public function test_an_unparsable_origin_is_refused_and_never_throws(): void
    {
        self::assertRejected(self::process('POST', ['Origin' => 'https://'], ['https://app.example']));
        self::assertRejected(self::process('POST', ['Sec-Fetch-Site' => 'cross-site', 'Origin' => 'https://'], ['https://app.example']));
    }

    public function test_a_trusted_origin_matches_in_normalised_form(): void
    {
        self::assertPassed(self::process(
            'POST',
            ['Sec-Fetch-Site' => 'cross-site', 'Origin' => 'https://a.example'],
            ['https://A.example:443'],
        ));
        self::assertPassed(self::process(
            'POST',
            ['Sec-Fetch-Site' => 'cross-site', 'Origin' => 'HTTPS://A.EXAMPLE:443'],
            ['https://a.example'],
        ));
    }

    public function test_a_trusted_origin_does_not_match_another_scheme_or_port(): void
    {
        self::assertRejected(self::process('POST', ['Sec-Fetch-Site' => 'cross-site', 'Origin' => 'http://partner.example'], ['https://partner.example']));
        self::assertRejected(self::process('POST', ['Sec-Fetch-Site' => 'cross-site', 'Origin' => 'https://partner.example:8443'], ['https://partner.example']));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidTrustedOrigins(): iterable
    {
        yield 'no scheme' => ['//partner.example'];
        yield 'no host' => ['https:'];
        yield 'bare word' => ['null'];
        yield 'unparsable' => ['https://'];
        yield 'userinfo' => ['https://user@partner.example'];
        yield 'root path' => ['https://partner.example/'];
        yield 'path' => ['https://partner.example/app'];
        yield 'query' => ['https://partner.example?x=1'];
        yield 'fragment' => ['https://partner.example#top'];
    }

    #[DataProvider('invalidTrustedOrigins')]
    public function test_an_invalid_trusted_origin_fails_construction(string $origin): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("\"{$origin}\"");

        new CrossOriginProtectionMiddleware([$origin]);
    }
}
