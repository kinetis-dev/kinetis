<?php

declare(strict_types=1);

namespace Kinetis\McpDocs;

use Composer\InstalledVersions;
use JsonException;
use Kinetis\McpDocs\Exception\DocsFetchException;
use Kinetis\McpProtocol\Exception\JsonRpcException;
use Kinetis\McpProtocol\McpApplication;
use Kinetis\McpProtocol\ProgressEmitter;
use Kinetis\McpProtocol\ProtocolContext;
use Kinetis\McpProtocol\ResourceDescription;
use Kinetis\McpProtocol\ResourceResult;
use Kinetis\McpProtocol\ServerInfo;
use Kinetis\McpProtocol\ToolAnnotations;
use Kinetis\McpProtocol\ToolDescription;
use Kinetis\McpProtocol\ToolResult;
use RuntimeException;
use stdClass;

/**
 * The Kinetis documentation as MCP resources, plus two tools: one reads
 * a bounded line window of a page, the other finds the lines of a page
 * that contain a literal string. The catalogue is fixed, so there are
 * no prompts, no subscriptions, and nothing a client can change:
 * listing, reading, windowing and searching are the whole surface, and
 * the protocol around them belongs to kinetis/mcp-protocol.
 *
 * {@see READ_TOOL} returns one bounded window of a page, which is how
 * a page is read; {@see SEARCH_TOOL} locates a term in one known page
 * so a window can be read around it; a resource read returns the whole
 * page, for a caller that needs all of it. Every page is served at the
 * release installed in the project, through {@see DocsFetcher} and its
 * disk cache; a window or a search reports the ref it was served from
 * and every fallback taken. Neither is a cursored or snapshotted read:
 * nothing about one call survives into the next except the cache.
 *
 * A fetch that fails is answered with a protocol error naming the URL
 * and the reason (GitHub's Retry-After included when it sent one) and
 * reported to the process's own diagnostic stream.
 */
// Not `readonly`: $diagnostics holds a stream, and `resource` is not a
// type a property can declare, which a readonly property requires.
final class DocsApplication implements McpApplication
{
    public const string SERVER_NAME = 'kinetis-mcp-docs';

    private const string PACKAGE = 'kinetis/mcp-docs';

    /**
     * The documentation-window tool's name. Exported because
     * kinetis/orbitron publishes this tool and routes its calls back
     * here, and because the suite drives it: one authority, never a
     * second copy of the string.
     */
    public const string READ_TOOL = 'kinetis_read_doc';

    /** The documentation-search tool's name, exported for the same reasons. */
    public const string SEARCH_TOOL = 'kinetis_search_doc';

    /** The most lines one window returns, which is also the default. */
    public const int MAX_LINE_COUNT = 200;

    /**
     * The most content bytes one window returns. Some pages carry lines
     * of several kilobytes, so a line count alone does not bound a
     * response.
     */
    public const int MAX_CONTENT_BYTES = 32768;

    /** The longest query a search may name, counted in Unicode characters. */
    public const int MAX_QUERY_LENGTH = 256;

    /** The most matches one search returns. */
    public const int MAX_MATCH_COUNT = 50;

    private const string INSTRUCTIONS = 'Resources are Kinetis documentation pages, served at the release '
        . 'installed in this project. Read them instead of answering about Kinetis from memory. Call '
        . 'resources/list, then ' . self::READ_TOOL . ' with a page URI from line 1; start at '
        . 'kinetis://docs/agent-workflow. Continue from the line it reports only while what you came to the page '
        . 'for is unresolved. To locate a named term in a known page, call ' . self::SEARCH_TOOL . ' with that '
        . 'URI and the literal term, then read a window around a line it reports. Read the same URI with '
        . 'resources/read when the whole page is what you need. Each tool result reports "ref", the release tag '
        . 'the page was served from, or "main" with a reason in "warnings" when the installed release could not '
        . 'be determined or does not carry the page; a page served from main can describe behavior newer than '
        . 'the installed release, so inspect matching installed source before treating a version-sensitive '
        . 'claim from it as settled.';

    private readonly DocsCatalogue $catalogue;

    private readonly DocsFetcher $fetcher;

    /**
     * The catalogue as last loaded and when, reused for
     * {@see DocsFetcher::MAIN_TTL_SECONDS}: a listing or a tool call
     * would otherwise read every catalogue again (and fetch a missing
     * one again) on every message.
     *
     * @var array{at: int, pages: list<DocsPage>}|null
     */
    private ?array $loaded = null;

    /** @var resource|null */
    private $diagnostics;

    /**
     * @param resource|null $diagnostics stream a fetch failure's real
     *     reason is written to; null discards it. Never stdout, which
     *     carries nothing but JSON-RPC frames.
     */
    public function __construct(?DocsFetcher $fetcher = null, $diagnostics = null)
    {
        $this->fetcher = $fetcher ?? new DocsFetcher();
        $this->catalogue = new DocsCatalogue($this->fetcher);
        $this->diagnostics = $diagnostics;
    }

    /**
     * The identity and instructions this server answers `initialize` with,
     * one authority for the binary and the suite alike. The version is the
     * one Composer records for the installed package.
     *
     * @throws RuntimeException when Composer records no version for this
     *         package, so the server cannot state its own version.
     */
    public static function serverInfo(): ServerInfo
    {
        $version = InstalledVersions::isInstalled(self::PACKAGE) ? InstalledVersions::getPrettyVersion(self::PACKAGE) : null;

        return new ServerInfo(
            self::SERVER_NAME,
            $version ?? throw new RuntimeException('No installed ' . self::PACKAGE . ' package was found, so the server cannot state its own version.'),
            self::INSTRUCTIONS,
        );
    }

    /**
     * @return list<ToolDescription>
     */
    #[\Override]
    public function tools(): array
    {
        return [self::readTool(), self::searchTool()];
    }

    /**
     * The documentation-window tool as this server publishes it: name,
     * description, schema and annotations authored here once. A consumer
     * that re-publishes this tool (kinetis/orbitron) includes this
     * description rather than restating it, so no client sees two
     * accounts of one tool.
     */
    public static function readTool(): ToolDescription
    {
        return new ToolDescription(
            self::READ_TOOL,
            'Reports one line window of one Kinetis documentation page as a JSON document: the way to read a '
            . 'page, starting at line 1. Takes the page URI, as resources/list reports it, and an optional window. '
            . 'A success reports "status", "uri", "ref", "warnings", "startLine", "endLine", "hasMore" and '
            . '"content"; "ref" is the release tag the page was served from, or "main" with the reason in '
            . '"warnings". Continue by calling again with "startLine" set to the reported "endLine" plus one; '
            . 'successive windows of one "ref" reconstruct the page exactly, since a release tag never changes '
            . 'and main is cached for ten minutes. A window ends at "lineCount" lines or '
            . self::MAX_CONTENT_BYTES . ' bytes of content, whichever comes first, so "endLine" can fall short of '
            . 'what was asked for; it always carries at least one line, which is the only case a window exceeds '
            . 'that size. A refusal reports "status": "error" and one of "resource_unknown", "line_out_of_range". '
            . 'Reading the same URI as a resource returns the whole page instead, when that is what is '
            . 'needed. Writes nothing.',
            [
                'type' => 'object',
                'properties' => [
                    'uri' => [
                        'type' => 'string',
                        'minLength' => 1,
                        'description' => 'A documentation page URI, as resources/list reports it.',
                    ],
                    'startLine' => [
                        'type' => 'integer',
                        'minimum' => 1,
                        'default' => 1,
                        'description' => 'The first line to return, counting from 1.',
                    ],
                    'lineCount' => [
                        'type' => 'integer',
                        'minimum' => 1,
                        'maximum' => self::MAX_LINE_COUNT,
                        'default' => self::MAX_LINE_COUNT,
                        'description' => 'How many lines to return.',
                    ],
                ],
                'required' => ['uri'],
                'additionalProperties' => false,
            ],
            self::annotations(),
        );
    }

    /**
     * The documentation-search tool as this server publishes it, authored
     * here once for the same reason as {@see readTool()} and annotated
     * the same way: it fetches the same page and changes nothing.
     */
    public static function searchTool(): ToolDescription
    {
        return new ToolDescription(
            self::SEARCH_TOOL,
            'Reports every line of one Kinetis documentation page that contains a literal string, as a JSON '
            . 'document: the way to locate a named term in a known page, then read a window around a line it '
            . 'reports with ' . self::READ_TOOL . '. Takes the page URI, as resources/list reports it, the exact '
            . 'string to look for, and an optional first line. The search is case-sensitive and literal, with no '
            . 'pattern, and compares each line without its line terminator, so a string spanning two lines '
            . 'matches nothing; it searches the one page it is given, never the catalogue. A success reports '
            . '"status", "uri", "ref", "warnings", "query", "startLine", "matches" and "hasMore", "ref" and '
            . '"warnings" as ' . self::READ_TOOL . ' reports them; each match is a "line" number and '
            . 'that line\'s "content", at most ' . self::MAX_MATCH_COUNT . ' of them, and no match is a success '
            . 'with an empty "matches". "hasMore" means a later line matches too: continue with "startLine" set '
            . 'to the last reported line plus one. A '
            . 'refusal reports "status": "error" and one of "resource_unknown", "line_out_of_range". Writes '
            . 'nothing.',
            [
                'type' => 'object',
                'properties' => [
                    'uri' => [
                        'type' => 'string',
                        'minLength' => 1,
                        'description' => 'A documentation page URI, as resources/list reports it.',
                    ],
                    'query' => [
                        'type' => 'string',
                        'minLength' => 1,
                        'maxLength' => self::MAX_QUERY_LENGTH,
                        'description' => 'The exact string a line must contain, matched case-sensitively.',
                    ],
                    'startLine' => [
                        'type' => 'integer',
                        'minimum' => 1,
                        'default' => 1,
                        'description' => 'The first line to scan, counting from 1.',
                    ],
                ],
                'required' => ['uri', 'query'],
                'additionalProperties' => false,
            ],
            self::annotations(),
        );
    }

    /**
     * Open-world because the page is fetched from the documentation
     * origin; read-only and idempotent because a call changes nothing
     * but the cache and the same call on an unchanged page answers the
     * same way.
     */
    private static function annotations(): ToolAnnotations
    {
        return new ToolAnnotations(readOnly: true, destructive: false, idempotent: true, openWorld: true);
    }

    /**
     * @return list<ResourceDescription>
     */
    #[\Override]
    public function resources(): array
    {
        $resources = [];

        foreach ($this->pages() as $page) {
            $resources[] = new ResourceDescription(
                $page->uri(),
                $page->name,
                $page->description,
                DocsCatalogue::MIME_TYPE,
            );
        }

        return $resources;
    }

    /**
     * The two tools this server publishes. Each validates its whole
     * schema before the catalogue is consulted: an argument the schema
     * has no reading of is a protocol error, not a refusal document,
     * while a well-typed URI the catalogue does not carry is a tool that
     * ran and refused.
     *
     * @throws JsonException when the document cannot be encoded, which
     *         {@see \Kinetis\McpProtocol\McpServer} contains
     */
    #[\Override]
    public function callTool(
        string $name,
        stdClass $arguments,
        ProgressEmitter $progress,
        ProtocolContext $protocol,
        ?object $context,
    ): ToolResult {
        // The server resolves a name against tools() before calling, so
        // the default arm answers only a caller driving this class
        // directly.
        return match ($name) {
            self::READ_TOOL => $this->window(...self::readArguments($arguments)),
            self::SEARCH_TOOL => $this->search(...self::searchArguments($arguments)),
            default => throw JsonRpcException::invalidParams("Unknown tool: \"{$name}\"."),
        };
    }

    #[\Override]
    public function readResource(string $uri, ?object $context): ResourceResult
    {
        $page = $this->find($uri);

        if ($page === null) {
            throw JsonRpcException::resourceNotFound($uri);
        }

        // A resource carries no field for the ref, so its fallbacks go
        // to the diagnostic stream.
        $document = $this->document($page);

        foreach ($document->warnings as $warning) {
            $this->reportDiagnostic("{$page->uri()} served from {$document->ref}: {$warning}");
        }

        return new ResourceResult($page->uri(), DocsCatalogue::MIME_TYPE, $document->text);
    }

    /**
     * Every catalogue page, loaded at most once per
     * {@see DocsFetcher::MAIN_TTL_SECONDS}, with a source that
     * contributes nothing reported to the diagnostic stream when it is
     * loaded. A page's own release is resolved on every read, so only
     * the listing can trail a dependency change, by that interval.
     *
     * @return list<DocsPage>
     */
    private function pages(): array
    {
        if ($this->loaded !== null && time() - $this->loaded['at'] < DocsFetcher::MAIN_TTL_SECONDS) {
            return $this->loaded['pages'];
        }

        ['pages' => $pages, 'warnings' => $warnings] = $this->catalogue->load();

        foreach ($warnings as $warning) {
            $this->reportDiagnostic($warning);
        }

        $this->loaded = ['at' => time(), 'pages' => $pages];

        return $pages;
    }

    private function find(string $uri): ?DocsPage
    {
        foreach ($this->pages() as $page) {
            if ($page->uri() === $uri) {
                return $page;
            }
        }

        return null;
    }

    /**
     * The page at the installed release. A resource read, a window and a
     * search share this, so all three resolve the ref, use the cache and
     * answer a failure identically. The fetcher refuses a body that is
     * not UTF-8, which could not be put into a JSON frame at all.
     */
    private function document(DocsPage $page): DocsDocument
    {
        try {
            return $this->fetcher->fetch($page->source, $page->path, $page->package);
        } catch (DocsFetchException $e) {
            $this->reportDiagnostic($e->getMessage());

            throw JsonRpcException::internalError("Could not read \"{$page->uri()}\": {$e->getMessage()}");
        }
    }

    /**
     * The page split after every newline, so each line keeps its own
     * ending (CRLF included), and a page with no final newline keeps
     * that. Concatenating the pieces reproduces the page byte for byte,
     * which is what lets successive windows of one unchanged page do
     * the same: each call reads and splits the page again, so that
     * guarantee holds while every window is served from the same ref
     * and content.
     *
     * A split point only ever follows a newline, so the sole empty piece
     * PREG_SPLIT_NO_EMPTY can drop is the one past a trailing newline.
     *
     * @return list<string>
     */
    private static function lines(string $text): array
    {
        $lines = preg_split('/(?<=\n)/', $text, flags: PREG_SPLIT_NO_EMPTY);
        \assert(is_array($lines));

        return $lines;
    }

    /**
     * One window of the page: its content and the last line it carries,
     * or the refusal.
     *
     * Two bounds end it: the requested line count, and the byte ceiling
     * that keeps a page of very long lines from returning megabytes for
     * 200 of them. A line that would pass the ceiling ends the window
     * before it, never in the middle of it.
     *
     * The first line is taken before the loop, and so whatever its size:
     * a window that returned nothing would leave a caller no line to
     * continue from, so a single line longer than the ceiling is served
     * whole, the one case a response exceeds it.
     *
     * @throws JsonException
     */
    private function window(string $uri, int $startLine, int $lineCount): ToolResult
    {
        $read = $this->pageLines($uri, $startLine);

        if ($read instanceof ToolResult) {
            return $read;
        }

        [$lines, $document] = $read;
        // @phpstan-ignore offsetAccess.notFound (startLine() admits 1 and up, and pageLines() refuses a start past the last line)
        $content = $lines[$startLine - 1];
        $endLine = $startLine;
        $total = count($lines);

        for ($line = $startLine + 1; $line < $startLine + $lineCount && $line <= $total; $line++) {
            // @phpstan-ignore offsetAccess.notFound (the loop stops at the last line)
            $next = $lines[$line - 1];

            if (strlen($content) + strlen($next) > self::MAX_CONTENT_BYTES) {
                break;
            }

            $content .= $next;
            $endLine = $line;
        }

        return self::result([
            'status' => 'ok',
            'uri' => $uri,
            'ref' => $document->ref,
            'warnings' => $document->warnings,
            'startLine' => $startLine,
            'endLine' => $endLine,
            'hasMore' => $endLine < $total,
            'content' => $content,
        ], isError: false);
    }

    /**
     * The lines from $startLine that contain $query, up to
     * {@see MAX_MATCH_COUNT} of them, or the refusal. Finding none is a
     * successful search with an empty list, not a refusal.
     *
     * The scan is literal and case-sensitive, and each line is compared
     * as it is reported (without its terminator), so a query carrying
     * a line ending matches nothing rather than the end of a line.
     *
     * Scanning stops at the first match past the cap. `hasMore` says
     * another one exists; the caller continues from the last reported
     * line plus one, which is why no cursor is returned.
     *
     * @throws JsonException
     */
    private function search(string $uri, string $query, int $startLine): ToolResult
    {
        $read = $this->pageLines($uri, $startLine);

        if ($read instanceof ToolResult) {
            return $read;
        }

        [$lines, $document] = $read;

        /** @var list<array{line: int, content: string}> $matches */
        $matches = [];
        $hasMore = false;

        foreach (array_slice($lines, $startLine - 1, preserve_keys: true) as $index => $content) {
            $line = $index + 1;

            // A line carries at most one terminator, at its end, because
            // the split point follows it.
            if (str_ends_with($content, "\n")) {
                $content = substr($content, 0, str_ends_with($content, "\r\n") ? -2 : -1);
            }

            if (!str_contains($content, $query)) {
                continue;
            }

            // The match past the cap is the only reason the scan runs on
            // this far: it answers hasMore, and it is not reported.
            if (count($matches) === self::MAX_MATCH_COUNT) {
                $hasMore = true;

                break;
            }

            $matches[] = ['line' => $line, 'content' => $content];
        }

        return self::result([
            'status' => 'ok',
            'uri' => $uri,
            'ref' => $document->ref,
            'warnings' => $document->warnings,
            'query' => $query,
            'startLine' => $startLine,
            'matches' => $matches,
            'hasMore' => $hasMore,
        ], isError: false);
    }

    /**
     * The lines of the catalogue page $uri names and the document they
     * came from, or the refusal both tools share: a URI outside the
     * catalogue, for which no page is fetched, or a start past the last
     * line of the page.
     *
     * @return array{list<string>, DocsDocument}|ToolResult
     * @throws JsonException
     */
    private function pageLines(string $uri, int $startLine): array|ToolResult
    {
        $page = $this->find($uri);

        if ($page === null) {
            return self::refuse('resource_unknown');
        }

        $document = $this->document($page);
        $lines = self::lines($document->text);

        if ($startLine > count($lines)) {
            return self::refuse('line_out_of_range');
        }

        return [$lines, $document];
    }

    /**
     * The window call's arguments, each validated for presence, type and
     * range, and every key the schema does not name refused.
     *
     * @return array{string, int, int}
     */
    private static function readArguments(stdClass $arguments): array
    {
        $values = self::members($arguments, ['uri', 'startLine', 'lineCount']);
        $lineCount = \array_key_exists('lineCount', $values) ? $values['lineCount'] : self::MAX_LINE_COUNT;

        if (!\is_int($lineCount) || $lineCount < 1 || $lineCount > self::MAX_LINE_COUNT) {
            throw JsonRpcException::invalidParams(
                '"lineCount" must be an integer between 1 and ' . self::MAX_LINE_COUNT . '.',
            );
        }

        return [self::uri($values), self::startLine($values), $lineCount];
    }

    /**
     * The search call's arguments, validated the same way and sharing
     * the URI and first-line checks with the window call.
     *
     * JSON Schema counts maxLength in characters, so the query's length
     * is counted in the same units: `strlen()` would refuse a query the
     * published schema admits as soon as it carries a multi-byte
     * character. `/./us` counts code points without requiring
     * ext-mbstring, and returns false only for a subject that is not
     * UTF-8, which a decoded JSON string cannot be.
     *
     * @return array{string, string, int}
     */
    private static function searchArguments(stdClass $arguments): array
    {
        $values = self::members($arguments, ['uri', 'query', 'startLine']);
        $query = $values['query'] ?? throw JsonRpcException::invalidParams('"query" is required.');

        if (!\is_string($query) || $query === '') {
            throw JsonRpcException::invalidParams('"query" must be a non-empty string.');
        }

        $length = preg_match_all('/./us', $query);

        if ($length === false || $length > self::MAX_QUERY_LENGTH) {
            throw JsonRpcException::invalidParams(
                '"query" must be at most ' . self::MAX_QUERY_LENGTH . ' characters.',
            );
        }

        return [self::uri($values), $query, self::startLine($values)];
    }

    /**
     * The call's members, with every key the schema does not name
     * refused.
     *
     * @param list<string> $known
     * @return array<string, mixed>
     */
    private static function members(stdClass $arguments, array $known): array
    {
        /** @var array<string, mixed> $values a decoded JSON object's members */
        $values = get_object_vars($arguments);
        $unknown = array_diff(array_keys($values), $known);

        if ($unknown !== []) {
            throw JsonRpcException::invalidParams('Unknown argument: "' . implode('", "', $unknown) . '".');
        }

        return $values;
    }

    /**
     * The required page URI, a non-empty string.
     *
     * @param array<string, mixed> $values
     */
    private static function uri(array $values): string
    {
        $uri = $values['uri'] ?? throw JsonRpcException::invalidParams('"uri" is required.');

        if (!\is_string($uri) || $uri === '') {
            throw JsonRpcException::invalidParams('"uri" must be a non-empty string.');
        }

        return $uri;
    }

    /**
     * The optional first line both tools count from, defaulting to 1.
     *
     * @param array<string, mixed> $values
     */
    private static function startLine(array $values): int
    {
        $startLine = \array_key_exists('startLine', $values) ? $values['startLine'] : 1;

        if (!\is_int($startLine) || $startLine < 1) {
            throw JsonRpcException::invalidParams('"startLine" must be an integer of at least 1.');
        }

        return $startLine;
    }

    /**
     * A refusal carries the code and nothing else, and comes back as an
     * MCP error result: the tool ran and concluded, so the code stays
     * readable rather than becoming a transport error.
     */
    private static function refuse(string $code): ToolResult
    {
        return self::result(['status' => 'error', 'code' => $code], isError: true);
    }

    /**
     * One document per result, as text (key order as built, slashes and
     * unicode left as written, and a single trailing newline) and as the
     * same array for `structuredContent`, so the two cannot differ.
     *
     * @param array<string, mixed> $body
     * @throws JsonException
     */
    private static function result(array $body, bool $isError): ToolResult
    {
        $text = json_encode(
            $body,
            JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        ) . "\n";

        return ToolResult::structured($text, $body, $isError);
    }

    private function reportDiagnostic(string $message): void
    {
        if ($this->diagnostics === null) {
            return;
        }

        fwrite($this->diagnostics, self::SERVER_NAME . ": {$message}\n");
    }
}
