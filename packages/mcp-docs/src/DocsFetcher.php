<?php

declare(strict_types=1);

namespace Kinetis\McpDocs;

use Closure;
use Composer\InstalledVersions;
use Kinetis\McpDocs\Exception\DocsFetchException;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Reads one file under a source repository's `docs/` at the release this
 * project has installed, over HTTPS, through the disk cache.
 *
 * The ref is the monorepo release tag of the file's package:
 * `<name without vendor>/v<X.Y.Z>`, from the version Composer reports as
 * installed. It is `main`, with a warning, when the package is not
 * installed, when its version is not a stable X.Y.Z, or when the tag
 * does not carry the file (404).
 *
 * A tag's content never changes, so a cached tag copy is served without
 * a request. A `main` copy is served for {@see MAIN_TTL_SECONDS}, then
 * fetched again. When the origin answers 429 or 5xx, or cannot be
 * reached, a cached copy is served however old it is, with a warning;
 * with no copy the failure is reported with GitHub's Retry-After.
 *
 * The client is a constructor argument so the suite can hand over a
 * Symfony MockHttpClient. TLS verification, no redirects, an idle
 * timeout, a total deadline and a streamed size cap bind every request.
 */
final readonly class DocsFetcher
{
    public const int MAIN_TTL_SECONDS = 600;

    private const string RAW_ORIGIN = 'https://raw.githubusercontent.com/';
    private const int IDLE_TIMEOUT_SECONDS = 10;
    private const int TOTAL_DEADLINE_SECONDS = 30;
    private const int MAX_BODY_BYTES = 4 * 1024 * 1024;

    private HttpClientInterface $client;

    private DocsCache $cache;

    /** @var Closure(string): ?string */
    private Closure $installedVersion;

    /**
     * @param string|null $cacheDirectory where fetched files are kept;
     *     null is {@see DocsCache::defaultDirectory()}
     * @param (Closure(string): ?string)|null $installedVersion the
     *     installed version of a package, or null when it is not
     *     installed; defaults to Composer's InstalledVersions
     */
    public function __construct(
        ?string $cacheDirectory = null,
        ?HttpClientInterface $client = null,
        ?Closure $installedVersion = null,
    ) {
        $this->cache = new DocsCache($cacheDirectory ?? DocsCache::defaultDirectory());
        $this->client = $client ?? HttpClient::create([
            'verify_peer' => true,
            'verify_host' => true,
            'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT,
            'max_redirects' => 0,
            'timeout' => self::IDLE_TIMEOUT_SECONDS,
            'max_duration' => self::TOTAL_DEADLINE_SECONDS,
            'headers' => ['Accept' => 'text/plain, text/markdown, application/json'],
        ]);
        $this->installedVersion = $installedVersion ?? static fn (string $package): ?string
            => InstalledVersions::isInstalled($package) ? InstalledVersions::getPrettyVersion($package) : null;
    }

    /**
     * `docs/$path` from $source, at $package's installed release.
     *
     * @throws DocsFetchException
     */
    public function fetch(DocsSource $source, string $path, string $package): DocsDocument
    {
        $warnings = [];
        $tag = $this->releaseTag($package, $warnings);

        if ($tag !== null) {
            $text = $this->fetchAt($source, "refs/tags/{$tag}", $path, cached: true, warnings: $warnings);

            if ($text !== null) {
                return new DocsDocument($text, $tag, $warnings);
            }

            $warnings[] = "docs/{$path} is not published at {$tag} on {$source->repository}; serving main.";
        }

        $text = $this->fetchAt($source, 'refs/heads/main', $path, cached: false, warnings: $warnings)
            ?? throw DocsFetchException::notFound(self::url($source, 'refs/heads/main', $path));

        return new DocsDocument($text, 'main', $warnings);
    }

    /**
     * The release tag of $package's installed version, or null with the
     * reason added to $warnings.
     *
     * @param list<string> $warnings
     */
    private function releaseTag(string $package, array &$warnings): ?string
    {
        $version = ($this->installedVersion)($package);

        if ($version === null) {
            $warnings[] = "{$package} is not installed in this project; serving main.";

            return null;
        }

        if (preg_match('/^v?(\d+\.\d+\.\d+)$/', $version, $match) !== 1) {
            $warnings[] = "{$package} is installed at {$version}, which is not a release; serving main.";

            return null;
        }

        $slash = strpos($package, '/');

        return substr($package, $slash === false ? 0 : $slash + 1) . "/v{$match[1]}";
    }

    /**
     * The file at $ref, from the cache or the origin, or null when the
     * origin has no such file.
     *
     * @param bool $cached true for a tag: a cached copy is final
     * @param list<string> $warnings
     * @throws DocsFetchException
     */
    private function fetchAt(DocsSource $source, string $ref, string $path, bool $cached, array &$warnings): ?string
    {
        $url = self::url($source, $ref, $path);
        $copy = $this->cache->read($url);

        if ($copy !== null && ($cached || $copy['age'] < self::MAIN_TTL_SECONDS)) {
            return $copy['text'];
        }

        try {
            [$status, $body, $retryAfter] = $this->request($url);
        } catch (DocsFetchException $e) {
            if ($copy === null) {
                throw $e;
            }

            $warnings[] = "{$e->getMessage()} Serving the copy cached {$copy['age']} seconds ago.";

            return $copy['text'];
        }

        if ($status === 200) {
            if (preg_match('//u', $body) !== 1) {
                throw DocsFetchException::notUtf8($url);
            }

            if (!$this->cache->write($url, $body)) {
                $warnings[] = "Could not cache {$url}.";
            }

            return $body;
        }

        if ($status === 404) {
            return null;
        }

        if ($status === 429 || $status >= 500) {
            if ($copy === null) {
                throw DocsFetchException::unavailable($url, $status, $retryAfter);
            }

            $warnings[] = "The origin answered {$status} for {$url}; serving the copy cached {$copy['age']} seconds ago.";

            return $copy['text'];
        }

        throw DocsFetchException::unexpectedStatus($url, $status);
    }

    /**
     * One bounded GET: the status, the body when it is 200, and the
     * Retry-After header when there is one.
     *
     * @return array{int, string, ?string}
     * @throws DocsFetchException
     */
    private function request(string $url): array
    {
        // Only Symfony's own failures are translated here. A
        // DocsFetchException raised inside the block is this class's own
        // verdict and implements none of Symfony's exception interfaces,
        // so it passes straight through.
        try {
            $response = $this->client->request('GET', $url, [
                'max_redirects' => 0,
                'timeout' => self::IDLE_TIMEOUT_SECONDS,
                'max_duration' => self::TOTAL_DEADLINE_SECONDS,
            ]);

            $status = $response->getStatusCode();

            if ($status !== 200) {
                $retryAfter = $response->getHeaders(false)['retry-after'][0] ?? null;
                $response->cancel();

                return [$status, '', $retryAfter];
            }

            $body = '';

            foreach ($this->client->stream($response) as $chunk) {
                $body .= $chunk->getContent();

                if (\strlen($body) > self::MAX_BODY_BYTES) {
                    $response->cancel();

                    throw DocsFetchException::tooLarge($url, self::MAX_BODY_BYTES);
                }
            }

            return [200, $body, null];
        } catch (ExceptionInterface $e) {
            throw DocsFetchException::transportFailed($url, $e->getMessage());
        }
    }

    private static function url(DocsSource $source, string $ref, string $path): string
    {
        return self::RAW_ORIGIN . "{$source->repository}/{$ref}/docs/{$path}";
    }
}
