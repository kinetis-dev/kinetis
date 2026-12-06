<?php

declare(strict_types=1);

namespace Kinetis\McpDocs\Tests;

use Closure;
use Composer\InstalledVersions;
use Kinetis\McpDocs\DocsApplication;
use Kinetis\McpDocs\DocsCatalogue;
use Kinetis\McpDocs\DocsFetcher;
use Kinetis\McpProtocol\McpServer;
use Kinetis\McpProtocol\StdioLoop;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The documentation catalogue as a real MCP server: driven through the
 * shared stdio loop, so what is asserted is the bytes a client reads.
 * The protocol's own rules are proved in kinetis/mcp-protocol; what
 * belongs here is this server's catalogue, its window and search tools,
 * its fetch failures, and its diagnostic policy.
 */
final class DocsApplicationTest extends TestCase
{
    private const string CATALOGUE = '{"version":1,"pages":[{"path":"index.md","title":"Kinetis",'
        . '"description":"Framework overview","package":"kinetis/framework"}]}';

    /** What both tools are annotated with, as a client reads it. */
    private const array ANNOTATIONS = [
        'readOnlyHint' => true,
        'destructiveHint' => false,
        'idempotentHint' => true,
        'openWorldHint' => true,
    ];

    public function test_initialize_answers_the_one_supported_revision_and_this_servers_identity(): void
    {
        $result = $this->frames([
            '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-11-25",'
            . '"capabilities":{},"clientInfo":{"name":"claude-code","version":"2.1.273"}}}',
        ])[0]['result'];

        self::assertSame('2025-06-18', $result['protocolVersion']);
        self::assertSame(DocsApplication::SERVER_NAME, $result['serverInfo']['name']);
        self::assertSame(InstalledVersions::getPrettyVersion('kinetis/mcp-docs'), $result['serverInfo']['version']);
        self::assertStringContainsString('kinetis://docs/agent-workflow', $result['instructions']);
    }

    /**
     * The server publishes its two tools and the catalogue, and nothing
     * else: no prompts and no subscriptions to invite.
     */
    public function test_initialize_advertises_tools_and_resources_and_nothing_else(): void
    {
        $result = $this->frames([
            '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18",'
            . '"capabilities":{},"clientInfo":{"name":"codex-mcp-client","version":"0.154.0"}}}',
        ])[0]['result'];

        self::assertSame(['tools', 'resources'], array_keys($result['capabilities']));
    }

    public function test_resources_list_carries_every_catalogue_page(): void
    {
        $resources = $this->frames(['{"jsonrpc":"2.0","id":1,"method":"resources/list"}'])[0]['result']['resources'];

        self::assertCount(1, $resources);
        self::assertSame('kinetis://docs/index', $resources[0]['uri']);
        self::assertSame(DocsCatalogue::MIME_TYPE, $resources[0]['mimeType']);
    }

    public function test_a_page_is_read_as_one_text_content_under_its_own_uri(): void
    {
        $contents = $this->frames(
            ['{"jsonrpc":"2.0","id":1,"method":"resources/read","params":{"uri":"kinetis://docs/index"}}'],
            new MockResponse("# Index\n\nline two\n"),
        )[0]['result']['contents'];

        self::assertSame([[
            'uri' => 'kinetis://docs/index',
            'mimeType' => DocsCatalogue::MIME_TYPE,
            'text' => "# Index\n\nline two\n",
        ]], $contents);
    }

    public function test_an_unknown_uri_uses_the_resource_not_found_code(): void
    {
        $error = $this->frames(
            ['{"jsonrpc":"2.0","id":1,"method":"resources/read","params":{"uri":"kinetis://docs/nope"}}'],
        )[0]['error'];

        self::assertSame(-32002, $error['code']);
        self::assertSame(['uri' => 'kinetis://docs/nope'], $error['data']);
    }

    /**
     * A fetch failure names the URL and the reason in the protocol
     * error, so the client can act on it, and reports the same to the
     * process's own diagnostic stream.
     */
    public function test_a_failed_fetch_names_its_reason_and_reports_it_to_stderr(): void
    {
        $diagnostics = fopen('php://memory', 'r+');
        self::assertIsResource($diagnostics);

        $frames = $this->frames(
            ['{"jsonrpc":"2.0","id":1,"method":"resources/read","params":{"uri":"kinetis://docs/index"}}'],
            new MockResponse('nope', ['http_code' => 404]),
            $diagnostics,
        );

        self::assertSame(-32603, $frames[0]['error']['code']);
        self::assertStringStartsWith('Could not read "kinetis://docs/index": Could not fetch ', $frames[0]['error']['message']);

        rewind($diagnostics);
        $reported = (string) stream_get_contents($diagnostics);
        self::assertStringContainsString(DocsApplication::SERVER_NAME, $reported);
        self::assertStringContainsString('(404)', $reported);
    }

    /**
     * A page that is not valid UTF-8 cannot go into a JSON frame at all,
     * so it is refused before the response is declared successful rather
     * than left to break the encode.
     */
    public function test_a_page_that_is_not_valid_utf8_is_refused(): void
    {
        $diagnostics = fopen('php://memory', 'r+');
        self::assertIsResource($diagnostics);

        $frames = $this->frames(
            ['{"jsonrpc":"2.0","id":1,"method":"resources/read","params":{"uri":"kinetis://docs/index"}}'],
            new MockResponse("\xC3\x28"),
            $diagnostics,
        );

        self::assertSame(-32603, $frames[0]['error']['code']);

        rewind($diagnostics);
        self::assertStringContainsString('is not valid UTF-8', (string) stream_get_contents($diagnostics));
    }

    /**
     * The initialize instructions and tool description both make a
     * bounded window the normal read and reserve the whole resource for
     * callers that need the complete page.
     */
    public function test_the_server_teaches_the_bounded_window_as_the_way_to_read_a_page(): void
    {
        $instructions = $this->frames([
            '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18",'
            . '"capabilities":{},"clientInfo":{"name":"claude-code","version":"2.1.273"}}}',
        ])[0]['result']['instructions'];

        self::assertStringContainsString(DocsApplication::READ_TOOL . ' with a page URI from line 1', $instructions);
        self::assertStringContainsString('only while what you came to the page for is unresolved', $instructions);
        self::assertStringContainsString('resources/read when the whole page is what you need', $instructions);
        self::assertStringNotContainsString('more than the client can take at once', $instructions);

        $description = $this->frames(
            ['{"jsonrpc":"2.0","id":1,"method":"tools/list"}'],
        )[0]['result']['tools'][0]['description'];

        self::assertStringContainsString('the way to read a page, starting at line 1', $description);
        self::assertStringNotContainsString('too large to take whole', $description);
    }

    /**
     * A named unknown in a long page is located with one search and then
     * read as one window around it, instead of window after window from
     * line 1.
     */
    public function test_the_server_teaches_search_then_a_window_to_locate_a_named_term(): void
    {
        $instructions = $this->frames([
            '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18",'
            . '"capabilities":{},"clientInfo":{"name":"claude-code","version":"2.1.273"}}}',
        ])[0]['result']['instructions'];

        self::assertStringContainsString(
            'To locate a named term in a known page, call ' . DocsApplication::SEARCH_TOOL
            . ' with that URI and the literal term, then read a window around a line it reports.',
            $instructions,
        );
        self::assertStringContainsString('last reported line plus one', DocsApplication::searchTool()->description);
    }

    public function test_the_window_tool_is_published_with_its_bounds_and_annotations(): void
    {
        $tools = $this->frames(['{"jsonrpc":"2.0","id":1,"method":"tools/list"}'])[0]['result']['tools'];

        self::assertSame([DocsApplication::READ_TOOL, DocsApplication::SEARCH_TOOL], array_column($tools, 'name'));
        self::assertSame(self::ANNOTATIONS, $tools[0]['annotations']);

        $schema = $tools[0]['inputSchema'];
        self::assertSame(['uri'], $schema['required']);
        self::assertFalse($schema['additionalProperties']);
        self::assertSame(['uri', 'startLine', 'lineCount'], array_keys($schema['properties']));
        self::assertSame(DocsApplication::MAX_LINE_COUNT, $schema['properties']['lineCount']['maximum']);
    }

    /**
     * The whole search schema as a client validates against it: closed,
     * the query bounded in characters, and annotated exactly as the
     * window is, because it fetches the same page and changes nothing.
     */
    public function test_the_search_tool_is_published_with_its_closed_schema_and_annotations(): void
    {
        $tools = $this->frames(['{"jsonrpc":"2.0","id":1,"method":"tools/list"}'])[0]['result']['tools'];

        self::assertSame(DocsApplication::SEARCH_TOOL, $tools[1]['name']);
        self::assertSame(self::ANNOTATIONS, $tools[1]['annotations']);
        self::assertSame([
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
                    'maxLength' => 256,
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
        ], $tools[1]['inputSchema']);
    }

    /**
     * No window asked for: the first line, and as many as the published
     * default admits.
     */
    public function test_a_window_defaults_to_the_first_page_of_lines(): void
    {
        $page = self::numberedLines(250);
        $document = $this->window(['uri' => 'kinetis://docs/index'], $page);

        self::assertSame('ok', $document['status']);
        self::assertSame('kinetis://docs/index', $document['uri']);
        self::assertSame(1, $document['startLine']);
        self::assertSame(DocsApplication::MAX_LINE_COUNT, $document['endLine']);
        self::assertTrue($document['hasMore']);
        self::assertSame(self::numberedLines(DocsApplication::MAX_LINE_COUNT), $document['content']);
    }

    /**
     * Every success states the ref it was served from. An installed
     * release is the page's tag, with nothing to warn about.
     */
    public function test_a_window_reports_the_release_tag_it_was_served_from(): void
    {
        $frames = $this->frames([self::call(['uri' => 'kinetis://docs/index'])], self::pageClient("one\n"), installed: '1.5.3');
        $document = self::document($frames[0]);

        self::assertSame('framework/v1.5.3', $document['ref']);
        self::assertSame([], $document['warnings']);
    }

    /**
     * A package with no installed release is served from main, and the
     * document says so.
     */
    public function test_a_search_reports_main_and_why_when_no_release_is_installed(): void
    {
        $document = $this->search(['uri' => 'kinetis://docs/index', 'query' => 'one'], "one\n");

        self::assertSame('main', $document['ref']);
        self::assertSame(['kinetis/framework is not installed in this project; serving main.'], $document['warnings']);
    }

    /**
     * `endLine` and `hasMore` describe the lines actually returned, so a
     * window running off the end of the page reports where it stopped
     * and that there is nothing after it.
     */
    public function test_a_window_at_the_end_of_a_page_reports_the_last_line_and_no_more(): void
    {
        $document = $this->window(
            ['uri' => 'kinetis://docs/index', 'startLine' => 2, 'lineCount' => 50],
            "one\ntwo\nthree\n",
        );

        self::assertSame(2, $document['startLine']);
        self::assertSame(3, $document['endLine']);
        self::assertFalse($document['hasMore']);
        self::assertSame("two\nthree\n", $document['content']);
    }

    /**
     * A line terminator belongs to the line it ends, and the last line
     * of a page that has none keeps none — which is what lets successive
     * windows rebuild the page byte for byte.
     */
    public function test_a_window_preserves_crlf_blank_lines_and_a_missing_final_newline(): void
    {
        $page = "first\r\nsecond\n\nno trailing newline";
        $document = $this->window(['uri' => 'kinetis://docs/index'], $page);

        self::assertSame(4, $document['endLine']);
        self::assertFalse($document['hasMore']);
        self::assertSame($page, $document['content']);
    }

    /**
     * The distinguishing case: 200 lines are asked for and the byte
     * ceiling is what ends the window, well short of them. The line that
     * would have passed the ceiling is left for the next call rather
     * than cut in half.
     */
    public function test_a_page_of_long_lines_stops_at_the_byte_ceiling_below_the_line_limit(): void
    {
        $page = self::longLines(20, 5000);
        $document = $this->window(['uri' => 'kinetis://docs/index'], $page);

        self::assertSame(6, $document['endLine']);
        self::assertLessThan(DocsApplication::MAX_LINE_COUNT, $document['endLine']);
        self::assertSame(30000, strlen($document['content']));
        self::assertLessThanOrEqual(DocsApplication::MAX_CONTENT_BYTES, strlen($document['content']));
        self::assertTrue($document['hasMore']);
    }

    /**
     * Continuation is the whole point of the bound: following `endLine`
     * to the end of a page that no single window can carry reconstructs
     * it exactly, with nothing dropped, repeated or re-encoded.
     */
    public function test_successive_windows_reconstruct_a_long_lined_page_exactly(): void
    {
        $page = self::longLines(20, 5000);
        $rebuilt = '';
        $startLine = 1;
        $windows = 0;

        do {
            $document = $this->window(['uri' => 'kinetis://docs/index', 'startLine' => $startLine], $page);
            $rebuilt .= $document['content'];
            $startLine = $document['endLine'] + 1;
            $windows++;

            self::assertLessThan(10, $windows, 'The continuation did not terminate.');
        } while ($document['hasMore'] === true);

        self::assertSame(4, $windows);
        self::assertSame($page, $rebuilt);
    }

    /**
     * The one case a window passes the ceiling. Returning nothing would
     * leave the caller no line to continue from, so the line is served
     * whole and the next call resumes after it.
     */
    public function test_a_single_line_larger_than_the_ceiling_is_returned_whole(): void
    {
        $page = str_repeat('x', 40000) . "\ntail\n";
        $first = $this->window(['uri' => 'kinetis://docs/index'], $page);

        self::assertSame(1, $first['endLine']);
        self::assertSame(40001, strlen($first['content']));
        self::assertGreaterThan(DocsApplication::MAX_CONTENT_BYTES, strlen($first['content']));
        self::assertTrue($first['hasMore']);

        $second = $this->window(['uri' => 'kinetis://docs/index', 'startLine' => 2], $page);

        self::assertSame("tail\n", $second['content']);
        self::assertFalse($second['hasMore']);
        self::assertSame($page, $first['content'] . $second['content']);
    }

    /**
     * A well-typed URI the catalogue does not carry is a tool that ran
     * and refused, so the code stays readable to the caller. No fetch is
     * made for it.
     */
    public function test_an_unknown_uri_is_a_failed_tool_document(): void
    {
        $frames = $this->frames([self::call(['uri' => 'kinetis://docs/nope'])]);

        self::assertArrayNotHasKey('error', $frames[0]);
        self::assertTrue($frames[0]['result']['isError']);
        self::assertSame(['status' => 'error', 'code' => 'resource_unknown'], self::document($frames[0]));
    }

    public function test_a_start_line_past_the_end_of_the_page_is_a_failed_tool_document(): void
    {
        $frames = $this->frames(
            [self::call(['uri' => 'kinetis://docs/index', 'startLine' => 4])],
            self::pageClient("one\ntwo\nthree\n"),
        );

        self::assertTrue($frames[0]['result']['isError']);
        self::assertSame(['status' => 'error', 'code' => 'line_out_of_range'], self::document($frames[0]));
    }

    /**
     * An argument the published schema has no reading of is a malformed
     * call, not a refusal a model should try to correct from a document:
     * every one of these is `-32602` before any page is fetched.
     */
    public function test_arguments_outside_the_published_schema_are_invalid_params(): void
    {
        $cases = [
            'no uri' => ['startLine' => 1],
            'empty uri' => ['uri' => ''],
            'uri of the wrong type' => ['uri' => 7],
            'unknown member' => ['uri' => 'kinetis://docs/index', 'lines' => 5],
            'start line below one' => ['uri' => 'kinetis://docs/index', 'startLine' => 0],
            'start line of the wrong type' => ['uri' => 'kinetis://docs/index', 'startLine' => '2'],
            'line count below one' => ['uri' => 'kinetis://docs/index', 'lineCount' => 0],
            'line count past the maximum' => [
                'uri' => 'kinetis://docs/index',
                'lineCount' => DocsApplication::MAX_LINE_COUNT + 1,
            ],
        ];

        foreach ($cases as $label => $arguments) {
            $frames = $this->frames([self::call($arguments)]);

            self::assertArrayNotHasKey('result', $frames[0], $label);
            self::assertSame(-32602, $frames[0]['error']['code'], $label);
        }
    }

    /**
     * A window read fetches the page the same way a resource read does,
     * so it answers a failure the same way: the URL and the reason, to
     * the client and to this server's own stream alike.
     */
    public function test_a_failed_fetch_under_the_window_tool_names_its_reason(): void
    {
        $diagnostics = fopen('php://memory', 'r+');
        self::assertIsResource($diagnostics);

        $frames = $this->frames(
            [self::call(['uri' => 'kinetis://docs/index'])],
            new MockResponse('nope', ['http_code' => 404]),
            $diagnostics,
        );

        self::assertSame(-32603, $frames[0]['error']['code']);
        self::assertStringStartsWith('Could not read "kinetis://docs/index": Could not fetch ', $frames[0]['error']['message']);

        rewind($diagnostics);
        $reported = (string) stream_get_contents($diagnostics);
        self::assertStringContainsString('(404)', $reported);
        self::assertStringContainsString('/refs/heads/main/docs/index.md', $frames[0]['error']['message']);
    }

    public function test_a_page_that_is_not_valid_utf8_is_refused_under_the_window_tool_too(): void
    {
        $diagnostics = fopen('php://memory', 'r+');
        self::assertIsResource($diagnostics);

        $frames = $this->frames(
            [self::call(['uri' => 'kinetis://docs/index'])],
            new MockResponse("\xC3\x28"),
            $diagnostics,
        );

        self::assertSame(-32603, $frames[0]['error']['code']);

        rewind($diagnostics);
        self::assertStringContainsString('is not valid UTF-8', (string) stream_get_contents($diagnostics));
    }

    /**
     * Literal and case-sensitive: a pattern character is itself, and a
     * line differing only in case does not match. Each match reports the
     * page's own line number and the line without its terminator — a
     * CRLF ending and the unterminated last line alike.
     */
    public function test_a_search_reports_each_literally_matching_line_without_its_terminator(): void
    {
        $page = "a.b first\r\nA.B upper\naxb pattern\n\nlast a.b";
        $document = $this->search(['uri' => 'kinetis://docs/index', 'query' => 'a.b'], $page);

        self::assertSame([
            'status' => 'ok',
            'uri' => 'kinetis://docs/index',
            'ref' => 'main',
            'warnings' => ['kinetis/framework is not installed in this project; serving main.'],
            'query' => 'a.b',
            'startLine' => 1,
            'matches' => [
                ['line' => 1, 'content' => 'a.b first'],
                ['line' => 5, 'content' => 'last a.b'],
            ],
            'hasMore' => false,
        ], $document);
    }

    /**
     * Finding nothing is an answer, not a refusal. A query carrying a
     * line terminator is compared against lines that no longer have
     * one, so it matches nothing — the two lines it spans included.
     */
    public function test_a_search_finding_nothing_is_an_empty_success_and_a_newline_matches_nothing(): void
    {
        $page = "first\r\nsecond\nthird\n";

        foreach (['absent', 'FIRST', "first\r\nsecond", "second\n", "\n"] as $query) {
            $document = $this->search(['uri' => 'kinetis://docs/index', 'query' => $query], $page);

            self::assertSame([], $document['matches'], json_encode($query, JSON_THROW_ON_ERROR));
            self::assertFalse($document['hasMore']);
        }
    }

    /**
     * The distinguishing case for the cap: 120 matching lines among 240,
     * three calls of at most 50, each continuing from the last reported
     * line plus one, report every one exactly once, and only the last
     * says nothing follows.
     */
    public function test_a_search_returns_at_most_fifty_matches_and_continues_from_the_last_line(): void
    {
        $page = '';

        for ($line = 1; $line <= 240; $line++) {
            $page .= $line % 2 === 0 ? "hit {$line}\n" : "miss {$line}\n";
        }

        $reported = [];
        $calls = [];
        $startLine = 1;

        do {
            $document = $this->search(
                ['uri' => 'kinetis://docs/index', 'query' => 'hit', 'startLine' => $startLine],
                $page,
            );
            $lines = array_column($document['matches'], 'line');
            $calls[] = [$startLine, count($lines), $document['hasMore']];
            $reported = [...$reported, ...$lines];
            $startLine = (int) end($lines) + 1;

            self::assertLessThan(10, count($calls), 'The continuation did not terminate.');
        } while ($document['hasMore'] === true);

        self::assertSame([[1, 50, true], [101, 50, true], [201, 20, false]], $calls);
        self::assertSame(range(2, 240, 2), $reported);
    }

    /**
     * Exactly 50 matches and nothing after them: the cap is reached but
     * no later line matches, so the search is complete.
     */
    public function test_a_search_with_exactly_fifty_matches_has_no_more(): void
    {
        $document = $this->search(
            ['uri' => 'kinetis://docs/index', 'query' => 'hit'],
            str_repeat("hit\n", DocsApplication::MAX_MATCH_COUNT) . "miss\n",
        );

        self::assertCount(DocsApplication::MAX_MATCH_COUNT, $document['matches']);
        self::assertFalse($document['hasMore']);
    }

    /**
     * The query's bound is counted in characters, as JSON Schema's
     * `maxLength` is: 256 three-byte characters are admitted, and one
     * more is `-32602`.
     */
    public function test_a_search_query_is_bounded_in_characters_not_bytes(): void
    {
        $query = str_repeat('€', DocsApplication::MAX_QUERY_LENGTH);
        $document = $this->search(['uri' => 'kinetis://docs/index', 'query' => $query], "{$query}\n");

        self::assertSame([['line' => 1, 'content' => $query]], $document['matches']);

        $frames = $this->frames([self::call(
            ['uri' => 'kinetis://docs/index', 'query' => $query . '€'],
            DocsApplication::SEARCH_TOOL,
        )]);

        self::assertSame(-32602, $frames[0]['error']['code']);
    }

    /**
     * The window's refusal vocabulary, reached the same way: a URI
     * outside the catalogue fetches nothing, and a first line past the
     * page is refused rather than answered with no matches.
     */
    public function test_a_search_refuses_an_unknown_uri_and_a_start_past_the_page(): void
    {
        $unknown = $this->frames([self::call(
            ['uri' => 'kinetis://docs/nope', 'query' => 'x'],
            DocsApplication::SEARCH_TOOL,
        )]);

        self::assertTrue($unknown[0]['result']['isError']);
        self::assertSame(['status' => 'error', 'code' => 'resource_unknown'], self::document($unknown[0]));

        $past = $this->frames(
            [self::call(
                ['uri' => 'kinetis://docs/index', 'query' => 'x', 'startLine' => 4],
                DocsApplication::SEARCH_TOOL,
            )],
            self::pageClient("one\ntwo\nthree\n"),
        );

        self::assertTrue($past[0]['result']['isError']);
        self::assertSame(['status' => 'error', 'code' => 'line_out_of_range'], self::document($past[0]));
    }

    /**
     * The search's own schema, not the window's: its query is required
     * and bounded, and the window's `lineCount` is as unknown to it as
     * any other member.
     */
    public function test_search_arguments_outside_the_published_schema_are_invalid_params(): void
    {
        $cases = [
            'no query' => ['uri' => 'kinetis://docs/index'],
            'empty query' => ['uri' => 'kinetis://docs/index', 'query' => ''],
            'query of the wrong type' => ['uri' => 'kinetis://docs/index', 'query' => 7],
            'query past the maximum' => [
                'uri' => 'kinetis://docs/index',
                'query' => str_repeat('x', DocsApplication::MAX_QUERY_LENGTH + 1),
            ],
            'no uri' => ['query' => 'x'],
            'uri of the wrong type' => ['uri' => 7, 'query' => 'x'],
            'unknown member' => ['uri' => 'kinetis://docs/index', 'query' => 'x', 'caseSensitive' => false],
            'the window\'s line count' => ['uri' => 'kinetis://docs/index', 'query' => 'x', 'lineCount' => 5],
            'start line below one' => ['uri' => 'kinetis://docs/index', 'query' => 'x', 'startLine' => 0],
            'start line of the wrong type' => ['uri' => 'kinetis://docs/index', 'query' => 'x', 'startLine' => '2'],
        ];

        foreach ($cases as $label => $arguments) {
            $frames = $this->frames([self::call($arguments, DocsApplication::SEARCH_TOOL)]);

            self::assertArrayNotHasKey('result', $frames[0], $label);
            self::assertSame(-32602, $frames[0]['error']['code'], $label);
        }
    }

    /**
     * A search fetches through the same path as a window and a resource
     * read, so a failed fetch and a page that is not UTF-8 answer the
     * same way, with the reason in the error and on the diagnostic stream.
     */
    public function test_a_failed_or_non_utf8_fetch_under_the_search_tool_names_its_reason(): void
    {
        $responses = [
            '(404)' => new MockResponse('nope', ['http_code' => 404]),
            'is not valid UTF-8' => new MockResponse("\xC3\x28"),
        ];

        foreach ($responses as $reason => $response) {
            $diagnostics = fopen('php://memory', 'r+');
            self::assertIsResource($diagnostics);

            $frames = $this->frames(
                [self::call(['uri' => 'kinetis://docs/index', 'query' => 'x'], DocsApplication::SEARCH_TOOL)],
                $response,
                $diagnostics,
            );

            self::assertSame(-32603, $frames[0]['error']['code'], $reason);
            self::assertStringContainsString($reason, $frames[0]['error']['message']);

            rewind($diagnostics);
            self::assertStringContainsString($reason, (string) stream_get_contents($diagnostics));
        }
    }

    /**
     * The handshake a real client opens with: the notification in the
     * middle is answered with nothing, so two frames come back for three
     * messages.
     */
    public function test_the_initialized_notification_is_answered_with_nothing(): void
    {
        $frames = $this->frames([
            '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18",'
            . '"capabilities":{},"clientInfo":{"name":"probe","version":"1.0"}}}',
            '{"jsonrpc":"2.0","method":"notifications/initialized"}',
            '{"jsonrpc":"2.0","id":2,"method":"resources/list"}',
        ]);

        self::assertCount(2, $frames);
        self::assertSame(1, $frames[0]['id']);
        self::assertSame(2, $frames[1]['id']);
    }

    /**
     * The window one call returns, for a catalogue page whose markdown
     * is $page.
     *
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function window(array $arguments, string $page): array
    {
        $frames = $this->frames([self::call($arguments)], self::pageClient($page));

        self::assertFalse($frames[0]['result']['isError']);

        return self::document($frames[0]);
    }

    /**
     * The search one call returns, for a catalogue page whose markdown
     * is $page.
     *
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function search(array $arguments, string $page): array
    {
        $frames = $this->frames([self::call($arguments, DocsApplication::SEARCH_TOOL)], self::pageClient($page));

        self::assertFalse($frames[0]['result']['isError']);

        return self::document($frames[0]);
    }

    /**
     * One `tools/call` message, for the window tool unless $tool names
     * the search.
     *
     * @param array<string, mixed> $arguments
     */
    private static function call(array $arguments, string $tool = DocsApplication::READ_TOOL): string
    {
        return json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => $tool, 'arguments' => $arguments],
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * The one text content block a result carries, decoded, after
     * asserting that `structuredContent` is that same document — so every
     * window, search and refusal asserted through here proves the parity.
     *
     * @param array<string, mixed> $frame
     * @return array<string, mixed>
     */
    private static function document(array $frame): array
    {
        $content = $frame['result']['content'];
        self::assertCount(1, $content);
        self::assertSame('text', $content[0]['type']);

        /** @var array<string, mixed> $document */
        $document = json_decode($content[0]['text'], associative: true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($document, $frame['result']['structuredContent']);

        return $document;
    }

    /**
     * A client serving $page to every request. Each read fetches the
     * page again and a MockResponse is consumed once, so a continuation
     * needs a fresh one per call rather than a single shared response.
     */
    private static function pageClient(string $page): Closure
    {
        return static fn (): MockResponse => new MockResponse($page);
    }

    /** $count lines, each naming its own number. */
    private static function numberedLines(int $count): string
    {
        $lines = '';

        for ($line = 1; $line <= $count; $line++) {
            $lines .= "line {$line}\n";
        }

        return $lines;
    }

    /** $count lines of exactly $bytes bytes each, terminator included. */
    private static function longLines(int $count, int $bytes): string
    {
        return str_repeat(str_repeat('x', $bytes - 1) . "\n", $count);
    }

    /**
     * A test catalogue of one page, `index.md`, behind every message; a
     * Vector catalogue answers 404, so that source contributes nothing.
     * $page answers each fetch of that page, and $installed is the
     * version every package reports as installed.
     *
     * @param list<string> $messages
     * @param MockResponse|(Closure(): MockResponse)|null $page
     * @param resource|null $diagnostics
     * @return list<array<string, mixed>>
     */
    private function frames(
        array $messages,
        MockResponse|Closure|null $page = null,
        $diagnostics = null,
        ?string $installed = null,
    ): array {
        $input = fopen('php://memory', 'r+');
        self::assertIsResource($input);
        fwrite($input, implode("\n", $messages) . "\n");
        rewind($input);

        $output = fopen('php://memory', 'r+');
        self::assertIsResource($output);

        $client = new MockHttpClient(static function (string $method, string $url) use ($page): MockResponse {
            if (str_ends_with($url, '/kinetis-dev/kinetis/refs/heads/main/docs/_extra/catalogue.json')
                || str_ends_with($url, '/kinetis-dev/kinetis/refs/tags/framework/v1.5.3/docs/_extra/catalogue.json')) {
                return new MockResponse(self::CATALOGUE);
            }

            if (str_contains($url, '/kinetis-dev/kinetis/') && str_ends_with($url, '/docs/index.md')) {
                return $page instanceof Closure ? $page() : ($page ?? new MockResponse(''));
            }

            return new MockResponse('', ['http_code' => 404]);
        });
        $cache = sys_get_temp_dir() . '/kinetis-mcp-docs-test-' . bin2hex(random_bytes(6));
        $application = new DocsApplication(
            new DocsFetcher($cache, $client, static fn (): ?string => $installed),
            $diagnostics,
        );

        new StdioLoop()->run(new McpServer(DocsApplication::serverInfo(), $application), $input, $output);

        rewind($output);
        $decoded = [];

        foreach (explode("\n", (string) stream_get_contents($output)) as $line) {
            if ($line !== '') {
                $decoded[] = json_decode($line, associative: true, flags: JSON_THROW_ON_ERROR);
            }
        }

        /** @var list<array<string, mixed>> */
        return $decoded;
    }
}
