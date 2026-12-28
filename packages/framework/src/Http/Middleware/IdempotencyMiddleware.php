<?php

declare(strict_types=1);

namespace Kinetis\Http\Middleware;

use InvalidArgumentException;
use Kinetis\Config\Config;
use Kinetis\Container\RequestScope;
use Kinetis\Http\CurrentUserInterface;
use Kinetis\Http\Middleware\Exception\IdempotencyUnavailableException;
use Kinetis\Logging\SafeLogger;
use Kinetis\Runtime\StreamableResponseInterface;
use Kinetis\SimpleCache\AtomicAddInterface;
use Kinetis\SimpleCache\NullSimpleCache;
use LogicException;
use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Psr\SimpleCache\CacheException;
use Psr\SimpleCache\CacheInterface;
use Throwable;

/**
 * Makes a retried POST or PATCH safe: the first request carrying an
 * `Idempotency-Key` runs the handler, and a retry with the same key and
 * the same request receives the stored response instead of running it
 * again (draft-ietf-httpapi-idempotency-key-header-08).
 *
 * A key belongs to the authenticated principal: the stored record is
 * named by sha256 over `CurrentUserInterface::id()` and the key, so two
 * principals sending the same key never meet, and a request with no
 * current user is a wiring error rather than an anonymous key space.
 * Register it after the authentication middleware, as route middleware.
 *
 * The claim is one {@see AtomicAddInterface::add()} of a pending record,
 * so exactly one of any number of concurrent requests with one key runs
 * the handler; the others receive 409 until it finishes. The pending
 * record expires after `IDEMPOTENCY_LOCK_SECONDS`, and that expiry is
 * the only fencing: a handler outliving it can be run a second time by a
 * retry, and the slower of the two writes its record last.
 *
 * What is stored follows how the handler ended. A returned response
 * below 500 is the outcome and is kept for `IDEMPOTENCY_TTL_SECONDS`,
 * without `Set-Cookie`. A returned 5xx, or anything thrown (a declared
 * 4xx and a validation failure included, since this runs inside the
 * ExceptionHandlerMiddleware that later renders them), releases the
 * claim so a retry runs the handler again. A streamed response, or a
 * body over `IDEMPOTENCY_MAX_RESPONSE_BYTES`, is recorded without its
 * body, and a retry receives a 422 saying it cannot be replayed. The
 * response the handler returned always goes out unchanged.
 *
 * A cache failure while claiming answers 503 without running the
 * handler. A cache failure while storing or releasing is logged as a
 * warning and the real outcome still goes out; the pending record then
 * answers 409 until the lock expires.
 *
 * Holds no request state on `$this`. Not final: `#[Middleware(...)]`
 * carries a class-string and no arguments, so a route that refuses a
 * request without a key names a thin subclass overriding
 * {@see required()}, the one extension point.
 */
class IdempotencyMiddleware implements MiddlewareInterface
{
    public const string HEADER = 'Idempotency-Key';

    /** Kinetis's own marker on a replayed response; not part of the draft. */
    public const string REPLAYED_HEADER = 'Idempotent-Replayed';

    public const string KEY_REUSED_TYPE = 'https://kinetis.dev/docs/middleware.html#idempotency-key-reused';

    public const string NOT_REPLAYABLE_TYPE = 'https://kinetis.dev/docs/middleware.html#idempotency-response-not-replayable';

    private const int MAX_KEY_LENGTH = 255;

    private const int READ_CHUNK = 8192;

    /**
     * One RFC 9651 sf-string and nothing else: printable ASCII between
     * double quotes, with `"` and `\` escaped by a backslash. Surrounding
     * spaces are what a Structured Field parser discards.
     */
    private const string SF_STRING = '/^ *"((?:[\x20\x21\x23-\x5B\x5D-\x7E]|\\\\["\\\\])*)" *$/D';

    private const string PENDING = 'pending';

    private const string COMPLETE = 'complete';

    private const string UNREPLAYABLE = 'unreplayable';

    private readonly AtomicAddInterface&CacheInterface $cache;

    private readonly int $ttlSeconds;

    private readonly int $lockSeconds;

    private readonly int $maxResponseBytes;

    public function __construct(
        CacheInterface $cache,
        private readonly RequestScope $scope,
        Config $config,
        private readonly LoggerInterface $logger,
    ) {
        if ($cache instanceof NullSimpleCache) {
            throw IdempotencyUnavailableException::nullCache();
        }

        if (!$cache instanceof AtomicAddInterface) {
            throw IdempotencyUnavailableException::notAtomic();
        }

        $this->cache = $cache;
        $this->ttlSeconds = self::positive($config, 'IDEMPOTENCY_TTL_SECONDS', 86400);
        $this->lockSeconds = self::positive($config, 'IDEMPOTENCY_LOCK_SECONDS', 60);
        $this->maxResponseBytes = self::positive($config, 'IDEMPOTENCY_MAX_RESPONSE_BYTES', 1048576);
    }

    /**
     * Whether a POST or PATCH without the header is refused with 400.
     * False lets it through untouched.
     */
    protected function required(): bool
    {
        return false;
    }

    #[\Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $method = $request->getMethod();

        if ($method !== 'POST' && $method !== 'PATCH') {
            return $handler->handle($request);
        }

        $lines = $request->getHeader(self::HEADER);

        if ($lines === []) {
            return $this->required()
                ? self::problem(400, 'about:blank', 'Bad Request', 'This operation requires an Idempotency-Key header.')
                : $handler->handle($request);
        }

        $principal = $this->principal();

        $key = count($lines) === 1 ? self::parseKey($lines[0]) : null;

        if ($key === null) {
            return self::problem(400, 'about:blank', 'Bad Request', 'The Idempotency-Key header must be one Structured Field string of 1 to 255 characters.');
        }

        $storeKey = 'idem.' . hash('sha256', $principal . "\0" . $key);
        $fingerprint = self::fingerprint($request);

        try {
            $claimed = $this->cache->add($storeKey, ['state' => self::PENDING, 'fingerprint' => $fingerprint], $this->lockSeconds);
            $existing = $claimed ? null : $this->cache->get($storeKey);
        } catch (CacheException $e) {
            SafeLogger::log($this->logger, LogLevel::ERROR, 'Idempotency key could not be claimed: {message}', [
                'message' => $e->getMessage(),
                'exception' => $e,
            ]);

            return self::unavailable();
        }

        if (!$claimed) {
            return self::answerExisting($existing, $fingerprint);
        }

        try {
            $response = $handler->handle($request);
        } catch (Throwable $e) {
            $this->release($storeKey);

            throw $e;
        }

        if ($response->getStatusCode() >= 500) {
            $this->release($storeKey);

            return $response;
        }

        $this->store($storeKey, $this->record($fingerprint, $response));

        return $response;
    }

    private function principal(): string
    {
        if (!$this->scope->has(CurrentUserInterface::class)) {
            throw new LogicException(
                'IdempotencyMiddleware found no CurrentUserInterface on the request scope: an Idempotency-Key '
                . 'belongs to the authenticated principal, so register it after the middleware that '
                . 'authenticates the request.',
            );
        }

        /** @var CurrentUserInterface $user */
        $user = $this->scope->get(CurrentUserInterface::class);

        return (string) $user->id();
    }

    /**
     * The key an sf-string carries, unescaped, or null when $line is not
     * exactly one sf-string of 1 to 255 characters.
     */
    private static function parseKey(string $line): ?string
    {
        if (preg_match(self::SF_STRING, $line, $matches) !== 1) {
            return null;
        }

        $key = preg_replace('/\\\\(.)/', '$1', $matches[1]) ?? '';
        $length = strlen($key);

        return $length >= 1 && $length <= self::MAX_KEY_LENGTH ? $key : null;
    }

    /**
     * sha256 over the method, the request target, the Content-Type and
     * the exact body bytes. The body is the seekable one
     * RequestBodyMiddleware staged; it is rewound before and after, so
     * the handler reads it from the start.
     */
    private static function fingerprint(ServerRequestInterface $request): string
    {
        $uri = $request->getUri();
        $query = $uri->getQuery();
        $context = hash_init('sha256');

        hash_update($context, $request->getMethod() . "\0" . $uri->getPath() . ($query !== '' ? '?' . $query : '') . "\0" . $request->getHeaderLine('Content-Type') . "\0");

        $body = $request->getBody();
        $body->rewind();

        while (!$body->eof()) {
            $chunk = $body->read(self::READ_CHUNK);

            if ($chunk === '') {
                break;
            }

            hash_update($context, $chunk);
        }

        $body->rewind();

        return hash_final($context);
    }

    private static function answerExisting(mixed $record, string $fingerprint): ResponseInterface
    {
        // Released or expired between the claim and the read: the
        // client's next attempt claims it.
        if ($record === null) {
            return self::outstanding();
        }

        if (!is_array($record) || !is_string($record['fingerprint'] ?? null)) {
            return self::unavailable();
        }

        if (!hash_equals($record['fingerprint'], $fingerprint)) {
            return self::problem(
                422,
                self::KEY_REUSED_TYPE,
                'Idempotency-Key is already used',
                'This Idempotency-Key was already used with a different request.',
            );
        }

        return match ($record['state'] ?? null) {
            self::PENDING => self::outstanding(),
            self::UNREPLAYABLE => self::problem(
                422,
                self::NOT_REPLAYABLE_TYPE,
                'Idempotency-Key response cannot be replayed',
                'The request with this Idempotency-Key completed, but its response was streamed or too large to store.',
            ),
            self::COMPLETE => self::replay($record),
            default => self::unavailable(),
        };
    }

    /**
     * @param array<array-key, mixed> $record
     */
    private static function replay(array $record): ResponseInterface
    {
        $status = $record['status'] ?? null;
        $reason = $record['reason'] ?? null;
        $headers = $record['headers'] ?? null;
        $body = $record['body'] ?? null;

        if (!is_int($status) || !is_string($reason) || !is_array($headers) || !is_string($body)) {
            return self::unavailable();
        }

        /** @var array<string, list<string>> $headers */
        return new Response($status, $headers, $body, '1.1', $reason)
            ->withHeader(self::REPLAYED_HEADER, 'true');
    }

    /**
     * @return array<string, mixed>
     */
    private function record(string $fingerprint, ResponseInterface $response): array
    {
        $body = $response instanceof StreamableResponseInterface ? null : $this->boundedContents($response->getBody());

        if ($body === null) {
            return ['state' => self::UNREPLAYABLE, 'fingerprint' => $fingerprint];
        }

        $headers = [];

        foreach ($response->getHeaders() as $name => $values) {
            if (strcasecmp((string) $name, 'Set-Cookie') !== 0) {
                $headers[(string) $name] = $values;
            }
        }

        return [
            'state' => self::COMPLETE,
            'fingerprint' => $fingerprint,
            'status' => $response->getStatusCode(),
            'reason' => $response->getReasonPhrase(),
            'headers' => $headers,
            'body' => $body,
        ];
    }

    /**
     * The whole body, or null when it is larger than the configured
     * ceiling or cannot be read without consuming it. Its cursor is left
     * where the handler left it.
     */
    private function boundedContents(StreamInterface $body): ?string
    {
        if (!$body->isSeekable()) {
            return null;
        }

        $size = $body->getSize();

        if ($size !== null && $size > $this->maxResponseBytes) {
            return null;
        }

        $position = $body->tell();
        $body->rewind();
        $contents = '';

        while (!$body->eof() && strlen($contents) <= $this->maxResponseBytes) {
            $chunk = $body->read(min(self::READ_CHUNK, $this->maxResponseBytes + 1 - strlen($contents)));

            if ($chunk === '') {
                break;
            }

            $contents .= $chunk;
        }

        $body->seek($position);

        return strlen($contents) <= $this->maxResponseBytes ? $contents : null;
    }

    /**
     * @param array<string, mixed> $record
     */
    private function store(string $storeKey, array $record): void
    {
        try {
            $stored = $this->cache->set($storeKey, $record, $this->ttlSeconds);
        } catch (CacheException $e) {
            $this->warn('Idempotency response could not be stored: {message}', $e);

            return;
        }

        if (!$stored) {
            $this->warn('Idempotency response could not be stored: the cache refused the write', null);
        }
    }

    private function release(string $storeKey): void
    {
        try {
            $this->cache->delete($storeKey);
        } catch (CacheException $e) {
            $this->warn('Idempotency key could not be released: {message}', $e);
        }
    }

    /**
     * Through SafeLogger: the handler's outcome is already decided, and a
     * throwing logger must not replace it.
     */
    private function warn(string $message, ?CacheException $e): void
    {
        SafeLogger::log($this->logger, LogLevel::WARNING, $message, $e === null ? [] : [
            'message' => $e->getMessage(),
            'exception' => $e,
        ]);
    }

    private static function outstanding(): ResponseInterface
    {
        return self::problem(
            409,
            'about:blank',
            'Conflict',
            'A request with this Idempotency-Key is still being processed.',
            ['Retry-After' => '1'],
        );
    }

    private static function unavailable(): ResponseInterface
    {
        return self::problem(503, 'about:blank', 'Service Unavailable', 'Idempotency keys cannot be checked right now.');
    }

    /**
     * An RFC 9457 problem details document, the shape
     * {@see \Kinetis\Http\ProblemDetailsValidationExceptionRenderer}
     * answers a validation failure with.
     *
     * @param array<string, string> $headers
     */
    private static function problem(int $status, string $type, string $title, string $detail, array $headers = []): ResponseInterface
    {
        return new Response(
            status: $status,
            headers: [...$headers, 'Content-Type' => 'application/problem+json'],
            body: json_encode([
                'type' => $type,
                'title' => $title,
                'status' => $status,
                'detail' => $detail,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
        );
    }

    private static function positive(Config $config, string $key, int $default): int
    {
        $value = $config->int($key, $default);

        if ($value < 1) {
            throw new InvalidArgumentException("{$key} must be a positive integer, got {$value}.");
        }

        return $value;
    }
}
