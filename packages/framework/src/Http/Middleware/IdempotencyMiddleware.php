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
use Kinetis\SimpleCache\AtomicLockInterface;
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
 * Each key has two cache entries: a lock, `idem.lock.<hash>`, and the
 * recorded outcome, `idem.<hash>`. A request takes the lock with
 * {@see AtomicLockInterface::acquireLock()} under a random token, so
 * exactly one of any number of concurrent requests with one key holds
 * it; the others receive the recorded outcome, or 409 while there is
 * none. The holder reads the record again before running the handler,
 * writes its own with {@see AtomicAddInterface::add()}, and releases the
 * lock with its token. The lock expires after `IDEMPOTENCY_LOCK_SECONDS`;
 * a handler outliving it can be run a second time by a retry. Neither
 * run disturbs the other's entries: a release removes only its own
 * token, and the first outcome written is the one kept.
 *
 * What is stored follows how the handler ended. A returned response
 * below 500 is the outcome and is kept for `IDEMPOTENCY_TTL_SECONDS`,
 * without `Set-Cookie`. A returned 5xx, or anything thrown (a declared
 * 4xx and a validation failure included, since this runs inside the
 * ExceptionHandlerMiddleware that later renders them), records nothing,
 * so a retry runs the handler again once the lock is released. A
 * streamed response, or a body over `IDEMPOTENCY_MAX_RESPONSE_BYTES`, is
 * recorded without its body, and a retry receives a 422 saying it
 * cannot be replayed. The response the handler returned always goes out
 * unchanged.
 *
 * A cache failure while locking or reading the record answers 503
 * without running the handler. A cache failure while storing or
 * releasing, and a release that finds the lock expired, is logged as a
 * warning and never replaces the handler's outcome: an unstored outcome
 * leaves the key free for a retry to run the handler again, and an
 * unreleased lock answers 409 until it expires.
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

    private const string COMPLETE = 'complete';

    private const string UNREPLAYABLE = 'unreplayable';

    private readonly AtomicAddInterface&AtomicLockInterface&CacheInterface $cache;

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

        if (!$cache instanceof AtomicAddInterface || !$cache instanceof AtomicLockInterface) {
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

        $hash = hash('sha256', $principal . "\0" . $key);
        $lockKey = 'idem.lock.' . $hash;
        $recordKey = 'idem.' . $hash;
        $fingerprint = self::fingerprint($request);
        $token = bin2hex(random_bytes(16));

        try {
            $locked = $this->cache->acquireLock($lockKey, $token, $this->lockSeconds);
            $existing = $locked ? null : $this->cache->get($recordKey);
        } catch (CacheException $e) {
            return $this->unchecked($e);
        }

        if (!$locked) {
            return self::answerExisting($existing, $fingerprint);
        }

        try {
            return $this->runOnce($request, $handler, $recordKey, $fingerprint);
        } finally {
            $this->release($lockKey, $token);
        }
    }

    /**
     * Under the lock. The record is read again because a request that
     * completed and released between this one's first attempt and its
     * lock has already written it.
     */
    private function runOnce(ServerRequestInterface $request, RequestHandlerInterface $handler, string $recordKey, string $fingerprint): ResponseInterface
    {
        try {
            $existing = $this->cache->get($recordKey);
        } catch (CacheException $e) {
            return $this->unchecked($e);
        }

        if ($existing !== null) {
            return self::answerExisting($existing, $fingerprint);
        }

        $response = $handler->handle($request);

        if ($response->getStatusCode() < 500) {
            $this->store($recordKey, $this->record($fingerprint, $response));
        }

        return $response;
    }

    private function unchecked(CacheException $e): ResponseInterface
    {
        SafeLogger::log($this->logger, LogLevel::ERROR, 'Idempotency key could not be checked: {message}', [
            'message' => $e->getMessage(),
            'exception' => $e,
        ]);

        return self::unavailable();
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
        // Another request holds the lock and has recorded nothing yet, or
        // released it without a record: the client's next attempt runs.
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
    /**
     * add(), not set(): a run whose lock expired must not overwrite the
     * outcome a later run already recorded.
     *
     * @param array<string, mixed> $record
     */
    private function store(string $recordKey, array $record): void
    {
        try {
            $stored = $this->cache->add($recordKey, $record, $this->ttlSeconds);
        } catch (CacheException $e) {
            $this->warn('Idempotency response could not be stored: {message}', $e);

            return;
        }

        if (!$stored) {
            $this->warn('Idempotency response was not stored: this key already has a recorded outcome, or the cache refused the write', null);
        }
    }

    private function release(string $lockKey, string $token): void
    {
        try {
            $released = $this->cache->releaseLock($lockKey, $token);
        } catch (CacheException $e) {
            $this->warn('Idempotency lock could not be released: {message}', $e);

            return;
        }

        if (!$released) {
            $this->warn('Idempotency lock expired or passed to another request before it was released', null);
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
