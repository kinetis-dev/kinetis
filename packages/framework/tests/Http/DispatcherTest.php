<?php

declare(strict_types=1);

namespace Kinetis\Tests\Http;

use Kinetis\Container\AppScope;
use Kinetis\Http\Dispatcher;
use Kinetis\Http\Exception\UnresolvableParameterException;
use Kinetis\Reflection\Exception\UnsupportedDefaultValueException;
use Kinetis\Http\Routing\RouteMatch;
use Kinetis\Http\Routing\Router;
use Kinetis\Instrumentation\NullTelemetry;
use Kinetis\Instrumentation\Telemetry;
use Kinetis\Tests\Http\Fixtures\BuiltinCoverageController;
use Kinetis\Tests\Http\Fixtures\ConstrainedParametersController;
use Kinetis\Tests\Http\Fixtures\ConstructionCountingController;
use Kinetis\Tests\Http\Fixtures\CreateUserRequest;
use Kinetis\Tests\Http\Fixtures\ClassTypedQueryController;
use Kinetis\Tests\Http\Fixtures\EmptyBodyRootController;
use Kinetis\Tests\Http\Fixtures\EnumDefaultParameterController;
use Kinetis\Tests\Http\Fixtures\EnumParameterController;
use Kinetis\Tests\Http\Fixtures\ImpossiblePathArrayController;
use Kinetis\Tests\Http\Fixtures\NoteController;
use Kinetis\Tests\Http\Fixtures\NullableFieldsController;
use Kinetis\Tests\Http\Fixtures\ObjectDefaultParameterController;
use Kinetis\Tests\Http\Fixtures\OrderController;
use Kinetis\Tests\Http\Fixtures\ObjectMapFieldController;
use Kinetis\Tests\Http\Fixtures\OrderItemsController;
use Kinetis\Tests\Http\Fixtures\PlainArrayFieldController;
use Kinetis\Tests\Http\Fixtures\QueryLiteralController;
use Kinetis\Tests\Http\Fixtures\RawRequestController;
use Kinetis\Tests\Http\Fixtures\RequiredTagSearchController;
use Kinetis\Tests\Http\Fixtures\RootedBodyController;
use Kinetis\Tests\Http\Fixtures\SecondBodyParameterController;
use Kinetis\Tests\Http\Fixtures\TagSearchController;
use Kinetis\Tests\Http\Fixtures\UnsupportedPathTypeController;
use Kinetis\Tests\Http\Fixtures\PresenceUnionQueryController;
use Kinetis\Tests\Http\Fixtures\UnionPathTypeController;
use Kinetis\Tests\Http\Fixtures\UnitEnumQueryController;
use Kinetis\Tests\Http\Fixtures\UnsupportedQueryTypeController;
use Kinetis\Tests\Http\Fixtures\UploadController;
use Kinetis\Tests\Http\Fixtures\UserController;
use Kinetis\Tests\Instrumentation\RecordingTelemetry;
use Kinetis\Tests\Validation\Fixtures\Priority;
use Kinetis\Tests\Validation\Fixtures\SortDirection;
use Nyholm\Psr7\ServerRequest;
use Nyholm\Psr7\Stream;
use Nyholm\Psr7\UploadedFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Kinetis\Validation\Exception\ValidationException;
use Kinetis\Validation\Hydrator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class DispatcherTest extends TestCase
{
    /**
     * Dispatcher reads a #[Body] DTO's raw bytes as JSON only under a
     * media type that names JSON; the media-type cases below send their
     * own header instead of this one.
     */
    private const array JSON_HEADERS = ['Content-Type' => 'application/json'];

    #[\Override]
    protected function tearDown(): void
    {
        Telemetry::global()->swap(new NullTelemetry());
    }

    private function dispatcher(): Dispatcher
    {
        $app = new AppScope();
        $app->boot();

        return new Dispatcher($app);
    }

    private function router(): Router
    {
        $router = new Router();
        $router->register(UserController::class);

        return $router;
    }

    /**
     * A binding failure is a thrown ValidationException carrying every
     * violation, not a response: Dispatcher renders none, so route
     * middleware can catch it and the terminal
     * ExceptionHandlerMiddleware renders whatever reaches it; see
     * KernelValidationRenderingTest for that end of the contract.
     *
     * grouped() is what these assertions read, since what they pin is
     * which field failed with which message; the segmented paths those
     * keys are projected from are asserted where a path is the subject.
     *
     * @return array<string, list<string>>
     */
    private function validationFailure(RouteMatch $match, ServerRequestInterface $request): array
    {
        return $this->failedDispatch(fn (): ResponseInterface => $this->dispatcher()->dispatch($match, $request))->grouped();
    }

    /**
     * @param callable(): ResponseInterface $dispatch
     */
    private function failedDispatch(callable $dispatch): ValidationException
    {
        try {
            $dispatch();
        } catch (ValidationException $e) {
            return $e;
        }

        self::fail('Expected the dispatch to fail validation.');
    }

    /**
     * A method without parameters binds nothing, so its request's
     * uploaded files are never read.
     */
    public function test_a_method_without_parameters_reads_no_uploaded_files(): void
    {
        $match = $this->router()->match('GET', '/users/dashboard');
        $request = new class ('GET', '/users/dashboard') extends ServerRequest {
            public int $uploadReads = 0;

            #[\Override]
            public function getUploadedFiles(): array
            {
                $this->uploadReads++;

                return parent::getUploadedFiles();
            }
        };

        $response = $this->dispatcher()->dispatch($match, $request);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(0, $request->uploadReads);
    }

    public function test_dispatches_a_body_bound_dto_and_returns_json(): void
    {
        $router = $this->router();
        $match = $router->match('POST', '/users');
        $request = new ServerRequest('POST', '/users', self::JSON_HEADERS, body: json_encode(['name' => 'Alon', 'email' => 'alon@example.com']));

        $response = $this->dispatcher()->dispatch($match, $request);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame(
            '{"name":"Alon","email":"alon@example.com"}',
            (string) $response->getBody(),
        );
        self::assertSame(
            ['name' => 'Alon', 'email' => 'alon@example.com'],
            json_decode((string) $response->getBody(), true),
        );
    }

    /**
     * A middleware that inspected the staged body leaves its cursor at
     * the end, where `getContents()` answers with an empty string. The
     * whole DTO still hydrates, because the body is read through the
     * representation that rewinds first.
     */
    public function test_a_body_bound_dto_hydrates_after_something_upstream_already_read_the_body(): void
    {
        $router = $this->router();
        $match = $router->match('POST', '/users');
        $request = new ServerRequest('POST', '/users', self::JSON_HEADERS, body: json_encode(['name' => 'Alon', 'email' => 'alon@example.com']));

        $body = $request->getBody();
        $body->getContents();
        self::assertSame($body->getSize(), $body->tell(), 'the cursor has to be at the end for this to prove anything');

        $response = $this->dispatcher()->dispatch($match, $request);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame(
            ['name' => 'Alon', 'email' => 'alon@example.com'],
            json_decode((string) $response->getBody(), true),
        );
    }

    public function test_dispatches_query_bound_scalars_with_defaults(): void
    {
        $router = $this->router();
        $match = $router->match('GET', '/users');
        $request = (new ServerRequest('GET', '/users'))->withQueryParams(['limit' => '5']);

        $response = $this->dispatcher()->dispatch($match, $request);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['page' => 1, 'limit' => 5], json_decode((string) $response->getBody(), true));
    }

    public function test_dispatches_a_path_bound_scalar(): void
    {
        $router = $this->router();
        $match = $router->match('GET', '/users/42');
        $request = new ServerRequest('GET', '/users/42');

        $response = $this->dispatcher()->dispatch($match, $request);

        self::assertSame(['id' => 42], json_decode((string) $response->getBody(), true));
    }

    public function test_a_server_request_interface_typed_parameter_receives_the_raw_request(): void
    {
        $router = new Router();
        $router->register(RawRequestController::class);
        $match = $router->match('GET', '/raw-request');
        $request = new ServerRequest('GET', '/raw-request');

        $response = $this->dispatcher()->dispatch($match, $request);

        self::assertSame(
            ['path' => '/raw-request', 'method' => 'GET'],
            json_decode((string) $response->getBody(), true),
        );
    }

    private function uploadRouter(): Router
    {
        $router = new Router();
        $router->register(UploadController::class);

        return $router;
    }

    public function test_a_multipart_body_is_read_from_parsed_body_not_json_decoded(): void
    {
        $router = $this->uploadRouter();
        $match = $router->match('POST', '/avatars');

        $avatar = new UploadedFile(Stream::create('fake image bytes'), 17, UPLOAD_ERR_OK, 'avatar.png', 'image/png');
        $request = (new ServerRequest('POST', '/avatars'))
            ->withHeader('Content-Type', 'multipart/form-data; boundary=----WebKitFormBoundary')
            ->withParsedBody(['name' => 'Alon'])
            ->withUploadedFiles(['avatar' => $avatar]);

        $response = $this->dispatcher()->dispatch($match, $request);

        self::assertSame(
            ['name' => 'Alon', 'filename' => 'avatar.png', 'contents' => 'fake image bytes'],
            json_decode((string) $response->getBody(), true),
        );
    }

    public function test_a_url_encoded_body_is_also_read_from_parsed_body(): void
    {
        $router = $this->uploadRouter();
        $match = $router->match('POST', '/avatars');

        $avatar = new UploadedFile(Stream::create('x'), 1, UPLOAD_ERR_OK, 'a.png', 'image/png');
        $request = (new ServerRequest('POST', '/avatars'))
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
            ->withParsedBody(['name' => 'Url Encoded'])
            ->withUploadedFiles(['avatar' => $avatar]);

        $response = $this->dispatcher()->dispatch($match, $request);

        self::assertSame('Url Encoded', json_decode((string) $response->getBody(), true)['name']);
    }

    /**
     * A media type is case-insensitive on its type/subtype, so a client
     * spelling the header this way is sending a form body and has to be
     * read as one.
     */
    public function test_a_mixed_case_form_content_type_is_read_from_parsed_body(): void
    {
        $router = $this->uploadRouter();
        $match = $router->match('POST', '/avatars');

        $avatar = new UploadedFile(Stream::create('x'), 1, UPLOAD_ERR_OK, 'a.png', 'image/png');
        $request = (new ServerRequest('POST', '/avatars'))
            ->withHeader('Content-Type', 'Application/X-WWW-Form-Urlencoded; charset=UTF-8')
            ->withParsedBody(['name' => 'Mixed Case'])
            ->withUploadedFiles(['avatar' => $avatar]);

        $response = $this->dispatcher()->dispatch($match, $request);

        self::assertSame('Mixed Case', json_decode((string) $response->getBody(), true)['name']);
    }

    /**
     * A longer media type that merely starts with a form one is a
     * different media type: not form-encoded, and not JSON either, so
     * neither getParsedBody() nor the raw bytes are read for it.
     */
    public function test_a_content_type_that_only_looks_like_a_form_type_is_refused(): void
    {
        $router = $this->uploadRouter();
        $match = $router->match('POST', '/avatars');

        $avatar = new UploadedFile(Stream::create('x'), 1, UPLOAD_ERR_OK, 'a.png', 'image/png');
        $request = (new ServerRequest('POST', '/avatars', body: '{"name":"From the body"}'))
            ->withHeader('Content-Type', 'application/x-www-form-urlencodedevil')
            ->withParsedBody(['name' => 'From the parsed body'])
            ->withUploadedFiles(['avatar' => $avatar]);

        $response = $this->dispatcher()->dispatch($match, $request);

        self::assertSame(415, $response->getStatusCode());
        self::assertStringNotContainsString(
            'urlencodedevil',
            (string) $response->getBody(),
            'the error may not echo the header the client sent',
        );
    }

    /**
     * `text/plain` is CORS-safelisted, so a browser sends it without a
     * preflight; a JSON document arriving under it is refused before the
     * DTO is hydrated or the controller runs.
     */
    public function test_a_json_document_sent_as_text_plain_is_refused_before_the_controller_runs(): void
    {
        $recording = new RecordingTelemetry();
        Telemetry::global()->swap($recording);

        $router = $this->router();
        $match = $router->match('POST', '/users');
        $request = new ServerRequest(
            'POST',
            '/users',
            ['Content-Type' => 'text/plain'],
            body: json_encode(['name' => 'Alon', 'email' => 'alon@example.com']),
        );

        $response = $this->dispatcher()->dispatch($match, $request);

        self::assertSame(415, $response->getStatusCode());
        self::assertNull($recording->firstCall('hydrationStarted'));
        self::assertNull($recording->firstCall('controllerInvoked'));
        self::assertStringNotContainsString('text/plain', (string) $response->getBody());
    }

    /**
     * The 415 lands before the container is asked for the controller, so
     * a constructor (or a factory registered for it) runs no
     * application side effect on behalf of a request that is refused.
     * The accepted request that follows proves the counter is live.
     */
    public function test_a_refused_media_type_never_constructs_the_controller(): void
    {
        ConstructionCountingController::$constructions = 0;

        $router = new Router();
        $router->register(ConstructionCountingController::class);
        $match = $router->match('POST', '/counted-users');
        $payload = json_encode(['name' => 'Alon', 'email' => 'alon@example.com']);

        $refused = $this->dispatcher()->dispatch(
            $match,
            new ServerRequest('POST', '/counted-users', ['Content-Type' => 'text/plain'], body: $payload),
        );

        self::assertSame(415, $refused->getStatusCode());
        self::assertSame(0, ConstructionCountingController::$constructions);

        $accepted = $this->dispatcher()->dispatch(
            $match,
            new ServerRequest('POST', '/counted-users', self::JSON_HEADERS, body: $payload),
        );

        self::assertSame(201, $accepted->getStatusCode());
        self::assertSame(1, ConstructionCountingController::$constructions);
    }

    /**
     * A body with no Content-Type at all describes nothing, so it is not
     * read as JSON either.
     */
    public function test_a_nonblank_body_with_no_content_type_is_refused_before_the_controller_runs(): void
    {
        $recording = new RecordingTelemetry();
        Telemetry::global()->swap($recording);

        $router = $this->router();
        $match = $router->match('POST', '/users');
        $request = new ServerRequest(
            'POST',
            '/users',
            body: json_encode(['name' => 'Alon', 'email' => 'alon@example.com']),
        );

        $response = $this->dispatcher()->dispatch($match, $request);

        self::assertSame(415, $response->getStatusCode());
        self::assertNull($recording->firstCall('hydrationStarted'));
        self::assertNull($recording->firstCall('controllerInvoked'));
    }

    /**
     * A subtype carrying the `+json` structured suffix is a JSON
     * document, and a media type matches whatever case it is spelled in.
     */
    #[DataProvider('jsonContentTypes')]
    public function test_a_json_media_type_hydrates_a_body_dto(string $contentType): void
    {
        $router = $this->router();
        $match = $router->match('POST', '/users');
        $request = new ServerRequest(
            'POST',
            '/users',
            ['Content-Type' => $contentType],
            body: json_encode(['name' => 'Alon', 'email' => 'alon@example.com']),
        );

        $response = $this->dispatcher()->dispatch($match, $request);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame(
            ['name' => 'Alon', 'email' => 'alon@example.com'],
            json_decode((string) $response->getBody(), true),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function jsonContentTypes(): iterable
    {
        yield 'structured suffix' => ['application/vnd.api+json'];
        yield 'mixed case with a parameter' => ['Application/JSON; charset=utf-8'];
    }

    /**
     * A route whose DTO is entirely optional accepts a request with no
     * body: there are no bytes for a media type to describe, so the
     * header is not consulted and the DTO hydrates from its own
     * defaults.
     *
     * @param array<string, string> $headers
     */
    #[DataProvider('blankBodiesWithUnreadableContentTypes')]
    public function test_a_blank_body_hydrates_an_all_optional_dto_whatever_the_content_type(
        string $body,
        array $headers,
    ): void {
        $router = $this->router();
        $match = $router->match('PATCH', '/users/42/preferences');
        $request = new ServerRequest('PATCH', '/users/42/preferences', $headers, body: $body);

        $response = $this->dispatcher()->dispatch($match, $request);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            ['id' => 42, 'theme' => null, 'notificationsEnabled' => true],
            json_decode((string) $response->getBody(), true),
        );
    }

    /**
     * @return iterable<string, array{string, array<string, string>}>
     */
    public static function blankBodiesWithUnreadableContentTypes(): iterable
    {
        yield 'empty, no header' => ['', []];
        yield 'empty, unsupported header' => ['', ['Content-Type' => 'application/octet-stream']];
        yield 'whitespace only, no header' => ["  \n\t ", []];
        yield 'whitespace only, unsupported header' => ["  \n\t ", ['Content-Type' => 'text/plain']];
    }

    public function test_an_uploaded_file_typed_parameter_receives_it_directly_without_body(): void
    {
        $router = $this->uploadRouter();
        $match = $router->match('POST', '/files');

        $file = new UploadedFile(Stream::create('contents'), 8, UPLOAD_ERR_OK, 'report.pdf', 'application/pdf');
        $request = (new ServerRequest('POST', '/files'))->withUploadedFiles(['file' => $file]);

        $response = $this->dispatcher()->dispatch($match, $request);

        self::assertSame(['filename' => 'report.pdf'], json_decode((string) $response->getBody(), true));
    }

    public function test_a_body_bound_dto_with_a_nested_dto_field_hydrates_end_to_end(): void
    {
        $router = new Router();
        $router->register(OrderController::class);
        $match = $router->match('POST', '/orders');

        $request = new ServerRequest('POST', '/orders', self::JSON_HEADERS, body: json_encode([
            'customerName' => 'Alon',
            'shippingAddress' => ['street' => '1 Infinite Loop', 'city' => 'Cupertino'],
        ]));

        $response = $this->dispatcher()->dispatch($match, $request);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame(
            ['id' => 1, 'customerName' => 'Alon', 'shippingAddress' => ['street' => '1 Infinite Loop', 'city' => 'Cupertino']],
            json_decode((string) $response->getBody(), true),
        );
    }

    public function test_a_nested_dtos_invalid_field_fails_under_its_own_segmented_path(): void
    {
        $router = new Router();
        $router->register(OrderController::class);
        $match = $router->match('POST', '/orders');

        $request = new ServerRequest('POST', '/orders', self::JSON_HEADERS, body: json_encode([
            'customerName' => 'Alon',
            'shippingAddress' => ['street' => 'x', 'city' => 'Cupertino'],
        ]));

        $errors = $this->validationFailure($match, $request);

        self::assertArrayHasKey('shippingAddress.street', $errors);
    }

    public function test_a_controller_returning_a_response_interface_is_passed_through_untouched(): void
    {
        $router = $this->router();
        $match = $router->match('GET', '/users/999/maybe');
        $request = new ServerRequest('GET', '/users/999/maybe');

        $response = $this->dispatcher()->dispatch($match, $request);

        self::assertSame(404, $response->getStatusCode());
        self::assertSame(
            ['error' => 'User 999 not found.'],
            json_decode((string) $response->getBody(), true),
        );
    }

    public function test_a_controller_returning_a_response_interface_does_not_use_the_route_status_when_returning_plain_data(): void
    {
        $router = $this->router();
        $match = $router->match('GET', '/users/42/maybe');
        $request = new ServerRequest('GET', '/users/42/maybe');

        $response = $this->dispatcher()->dispatch($match, $request);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['id' => 42], json_decode((string) $response->getBody(), true));
    }

    public function test_an_invalid_body_fails_validation_instead_of_running_the_controller(): void
    {
        $router = $this->router();
        $match = $router->match('POST', '/users');
        $request = new ServerRequest('POST', '/users', self::JSON_HEADERS, body: json_encode(['name' => 'Al', 'email' => 'not-an-email']));

        $errors = $this->validationFailure($match, $request);

        self::assertArrayHasKey('name', $errors);
        self::assertArrayHasKey('email', $errors);
    }

    // --- A syntactically invalid or non-object JSON body is a 400,
    // distinct from a field-validation failure, never silently
    // treated as an empty/default body. ---

    public function test_malformed_json_body_returns_400(): void
    {
        $router = $this->router();
        $match = $router->match('POST', '/users');
        $request = new ServerRequest('POST', '/users', self::JSON_HEADERS, body: '{"name": "unterminated');

        $response = $this->dispatcher()->dispatch($match, $request);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(
            ['error' => 'Request body is not valid JSON.'],
            json_decode((string) $response->getBody(), true),
        );
    }

    /**
     * @return iterable<string, list<string>>
     */
    public static function nonObjectJsonBodies(): iterable
    {
        yield 'JSON null' => ['null'];
        yield 'a JSON string' => ['"just a string"'];
        yield 'a JSON number' => ['42'];
        yield 'a JSON boolean' => ['true'];
    }

    #[DataProvider('nonObjectJsonBodies')]
    public function test_a_syntactically_valid_but_non_object_json_body_returns_400(string $body): void
    {
        $router = $this->router();
        $match = $router->match('POST', '/users');
        $request = new ServerRequest('POST', '/users', self::JSON_HEADERS, body: $body);

        $response = $this->dispatcher()->dispatch($match, $request);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(
            ['error' => 'Request body must be a JSON object.'],
            json_decode((string) $response->getBody(), true),
        );
    }

    public function test_an_empty_body_is_treated_as_no_data_not_a_malformed_body_error(): void
    {
        $router = $this->router();
        $match = $router->match('PATCH', '/users/42/preferences');
        $request = new ServerRequest('PATCH', '/users/42/preferences', self::JSON_HEADERS, body: '');

        $response = $this->dispatcher()->dispatch($match, $request);

        // An all-optional #[Body] DTO with no data at all is exactly what
        // an empty body should produce: the fields fall back to their
        // own defaults, the same as a plain `{}` body already does.
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            ['id' => 42, 'theme' => null, 'notificationsEnabled' => true],
            json_decode((string) $response->getBody(), true),
        );
    }

    public function test_a_malformed_body_is_rejected_even_when_every_field_is_optional(): void
    {
        $router = $this->router();
        $match = $router->match('PATCH', '/users/42/preferences');
        $request = new ServerRequest('PATCH', '/users/42/preferences', self::JSON_HEADERS, body: 'null');

        $response = $this->dispatcher()->dispatch($match, $request);

        self::assertSame(400, $response->getStatusCode());
    }

    /**
     * A #[Body] parameter is a DTO, so a top-level JSON array is a 400
     * even when every field of the DTO has a default and `[]` would
     * otherwise hydrate as cleanly as `{}`.
     */
    public function test_a_top_level_json_array_body_returns_400_for_an_all_default_dto(): void
    {
        $router = $this->router();
        $match = $router->match('PATCH', '/users/42/preferences');
        $request = new ServerRequest('PATCH', '/users/42/preferences', self::JSON_HEADERS, body: '[]');

        $response = $this->dispatcher()->dispatch($match, $request);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(
            ['error' => 'Request body must be a JSON object.'],
            json_decode((string) $response->getBody(), true),
        );
    }

    // --- A #[Query]/path value with the wrong shape fails validation
    // rather than casting silently wrong ("not-a-number" -> 0, an
    // array -> 1, a non-numeric path segment -> 0). ---

    public function test_a_non_numeric_query_value_fails_validation_instead_of_casting_to_zero(): void
    {
        $router = $this->router();
        $match = $router->match('GET', '/users');
        $request = (new ServerRequest('GET', '/users'))->withQueryParams(['page' => 'not-a-number']);

        $errors = $this->validationFailure($match, $request);

        self::assertArrayHasKey('page', $errors);
    }

    /**
     * A #[Query]/path value is always a raw string, so it is the source
     * where `int`'s string rule decides everything: only a plain base-10
     * integer spelling binds, and every other spelling fails validation
     * rather than becoming a value the cast silently reinterprets.
     *
     * @return iterable<string, list<string>>
     */
    public static function nonIntegerQueryStrings(): iterable
    {
        yield 'a fractional string' => ['1.5'];
        yield 'a string a double cannot tell from 1' => ['1.0000000000000001'];
        yield 'a decimal-spelled string' => ['2.0'];
        yield 'an exponent-spelled string' => ['4.2e1'];
    }

    #[DataProvider('nonIntegerQueryStrings')]
    public function test_a_non_integer_query_value_for_an_int_parameter_fails_validation_instead_of_truncating(string $page): void
    {
        $router = $this->router();
        $match = $router->match('GET', '/users');
        $request = (new ServerRequest('GET', '/users'))->withQueryParams(['page' => $page]);

        $errors = $this->validationFailure($match, $request);

        self::assertSame(['must be an integer within the platform integer range.'], $errors['page']);
    }

    public function test_an_integer_query_string_is_still_accepted_for_an_int_parameter(): void
    {
        $router = $this->router();
        $match = $router->match('GET', '/users');
        $request = (new ServerRequest('GET', '/users'))->withQueryParams(['page' => '2']);

        $response = $this->dispatcher()->dispatch($match, $request);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['page' => 2, 'limit' => 20], json_decode((string) $response->getBody(), true));
    }

    /**
     * A path placeholder captures one raw string too, so the identical
     * rule applies where a route binds `{id}` to an `int`.
     */
    public function test_a_non_integer_path_segment_fails_validation_instead_of_truncating(): void
    {
        $router = $this->router();
        $match = $router->match('GET', '/users/1.5');
        $request = new ServerRequest('GET', '/users/1.5');

        $errors = $this->validationFailure($match, $request);

        self::assertSame(['must be an integer within the platform integer range.'], $errors['id']);
    }

    public function test_an_array_style_query_value_fails_validation_instead_of_casting_to_one(): void
    {
        $router = $this->router();
        $match = $router->match('GET', '/users');
        $request = (new ServerRequest('GET', '/users'))->withQueryParams(['page' => ['1', '2']]);

        $errors = $this->validationFailure($match, $request);

        self::assertSame(['must be an integer, array given.'], $errors['page']);
    }

    public function test_a_non_numeric_path_segment_fails_validation_instead_of_casting_to_zero(): void
    {
        $router = $this->router();
        $match = $router->match('GET', '/users/abc');
        $request = new ServerRequest('GET', '/users/abc');

        $errors = $this->validationFailure($match, $request);

        self::assertArrayHasKey('id', $errors);
    }

    public function test_multiple_query_type_mismatches_on_one_route_are_all_reported_together(): void
    {
        $router = $this->router();
        $match = $router->match('GET', '/users');
        $request = (new ServerRequest('GET', '/users'))->withQueryParams(['page' => 'x', 'limit' => 'y']);

        $errors = $this->validationFailure($match, $request);

        self::assertArrayHasKey('page', $errors);
        self::assertArrayHasKey('limit', $errors);
    }

    // --- #[Query]/path-parameter Constraint attributes are enforced. ---

    private function constrainedRouter(): Router
    {
        $router = new Router();
        $router->register(ConstrainedParametersController::class);

        return $router;
    }

    public function test_a_query_constraint_violation_fails_validation(): void
    {
        $router = $this->constrainedRouter();
        $match = $router->match('GET', '/probe');
        $request = (new ServerRequest('GET', '/probe'))->withQueryParams(['page' => '-999', 'sort' => 'DROP']);

        $errors = $this->validationFailure($match, $request);

        self::assertArrayHasKey('page', $errors);
        self::assertArrayHasKey('sort', $errors);
    }

    public function test_a_query_value_satisfying_its_constraint_is_accepted(): void
    {
        $router = $this->constrainedRouter();
        $match = $router->match('GET', '/probe');
        $request = (new ServerRequest('GET', '/probe'))->withQueryParams(['page' => '5', 'sort' => 'desc']);

        $response = $this->dispatcher()->dispatch($match, $request);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['page' => 5, 'sort' => 'desc'], json_decode((string) $response->getBody(), true));
    }

    public function test_a_path_parameter_constraint_violation_fails_validation(): void
    {
        $router = $this->constrainedRouter();
        $match = $router->match('GET', '/items/abc');
        $request = new ServerRequest('GET', '/items/abc');

        $errors = $this->validationFailure($match, $request);

        self::assertArrayHasKey('code', $errors);
    }

    public function test_a_path_parameter_satisfying_its_constraint_is_accepted(): void
    {
        $router = $this->constrainedRouter();
        $match = $router->match('GET', '/items/ABC');
        $request = new ServerRequest('GET', '/items/ABC');

        $response = $this->dispatcher()->dispatch($match, $request);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['code' => 'ABC'], json_decode((string) $response->getBody(), true));
    }

    public function test_derive_plan_tags_body_query_path_and_default_sources_correctly(): void
    {
        $router = $this->router();
        $indexRoute = $router->match('GET', '/users')->route;
        $showRoute = $router->match('GET', '/users/42')->route;

        $indexPlan = Dispatcher::derivePlan(new \ReflectionMethod(UserController::class, 'index'), $indexRoute);
        self::assertSame('page', $indexPlan[0]['name']);
        self::assertSame('query', $indexPlan[0]['source']);
        self::assertTrue($indexPlan[0]['hasDefault']);
        self::assertSame(1, $indexPlan[0]['defaultValue']);

        $showPlan = Dispatcher::derivePlan(new \ReflectionMethod(UserController::class, 'show'), $showRoute);
        self::assertSame('id', $showPlan[0]['name']);
        self::assertSame('path', $showPlan[0]['source']);

        $storeRoute = $router->match('POST', '/users')->route;
        $storePlan = Dispatcher::derivePlan(new \ReflectionMethod(UserController::class, 'store'), $storeRoute);
        self::assertSame('data', $storePlan[0]['name']);
        self::assertSame('body', $storePlan[0]['source']);
        self::assertSame('Kinetis\Tests\Http\Fixtures\CreateUserRequest', $storePlan[0]['dtoClass']);

        $rawRouter = new Router();
        $rawRouter->register(RawRequestController::class);
        $rawRoute = $rawRouter->match('GET', '/raw-request')->route;
        $rawPlan = Dispatcher::derivePlan(new \ReflectionMethod(RawRequestController::class, 'show'), $rawRoute);
        self::assertSame('request', $rawPlan[0]['source']);
    }

    public function test_a_hand_built_plan_resolves_a_request_identically_to_the_live_path(): void
    {
        $app = new AppScope();
        $app->boot();

        $plan = [
            'Kinetis\Tests\Http\Fixtures\UserController::show' => [
                ['name' => 'id', 'source' => 'path', 'dtoClass' => null, 'bodyRoot' => null, 'scalarType' => 'int', 'enumClass' => null, 'hasDefault' => false, 'defaultValue' => null, 'allowsNull' => false, 'constraints' => []],
            ],
        ];

        $dispatcher = new Dispatcher($app, $plan);
        $match = $this->router()->match('GET', '/users/42');
        $response = $dispatcher->dispatch($match, new ServerRequest('GET', '/users/42'));

        self::assertSame(['id' => 42], json_decode((string) $response->getBody(), true));
    }

    public function test_a_route_absent_from_the_plan_map_falls_back_to_live_reflection(): void
    {
        $app = new AppScope();
        $app->boot();

        // Binding plans keyed for a completely different route; this one
        // must still dispatch correctly via live derivePlan().
        $dispatcher = new Dispatcher($app, ['SomeOther\Class::method' => []]);
        $match = $this->router()->match('GET', '/users/42');
        $response = $dispatcher->dispatch($match, new ServerRequest('GET', '/users/42'));

        self::assertSame(['id' => 42], json_decode((string) $response->getBody(), true));
    }

    public function test_an_explicitly_null_body_field_for_a_non_nullable_parameter_fails_validation(): void
    {
        $router = new Router();
        $router->register(NoteController::class);
        $match = $router->match('POST', '/notes');
        $request = new ServerRequest('POST', '/notes', self::JSON_HEADERS, body: json_encode(['title' => null, 'subtitle' => null]));

        $errors = $this->validationFailure($match, $request);

        self::assertSame(['must not be null.'], $errors['title']);
    }

    public function test_an_explicitly_null_body_field_for_a_nullable_parameter_dispatches_normally(): void
    {
        $router = new Router();
        $router->register(NoteController::class);
        $match = $router->match('POST', '/notes');
        $request = new ServerRequest('POST', '/notes', self::JSON_HEADERS, body: json_encode(['title' => 'hello', 'subtitle' => null]));

        $response = $this->dispatcher()->dispatch($match, $request);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame(['title' => 'hello', 'subtitle' => null], json_decode((string) $response->getBody(), true));
    }

    public function test_a_missing_required_query_parameter_fails_validation(): void
    {
        $router = new Router();
        $router->register(NoteController::class);
        $match = $router->match('GET', '/notes/search');

        $errors = $this->validationFailure($match, new ServerRequest('GET', '/notes/search'));

        self::assertSame(['is required.'], $errors['term']);
    }

    public function test_a_missing_nullable_query_parameter_resolves_to_null(): void
    {
        $router = new Router();
        $router->register(NoteController::class);
        $match = $router->match('GET', '/notes/filter');

        $response = $this->dispatcher()->dispatch($match, new ServerRequest('GET', '/notes/filter'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['term' => null], json_decode((string) $response->getBody(), true));
    }

    public function test_a_missing_uploaded_file_for_a_non_nullable_parameter_fails_validation(): void
    {
        $router = new Router();
        $router->register(UploadController::class);
        $match = $router->match('POST', '/files');

        $errors = $this->validationFailure($match, new ServerRequest('POST', '/files'));

        self::assertSame(['is required.'], $errors['file']);
    }

    // KINETIS-75: proving real dispatch outcomes match exactly what
    // JsonSchema now declares: a defaultless nullable field rejects
    // omission but accepts an explicit null; a defaulted nullable field
    // (scalar, nested DTO, or #[ListOf] array) accepts both omission and
    // an explicit null.

    private function nullableFieldsRouter(): Router
    {
        $router = new Router();
        $router->register(NullableFieldsController::class);

        return $router;
    }

    public function test_a_defaultless_nullable_field_rejects_omission(): void
    {
        $match = $this->nullableFieldsRouter()->match('POST', '/nullable-fields');
        $request = new ServerRequest('POST', '/nullable-fields', self::JSON_HEADERS, body: '{}');

        $errors = $this->validationFailure($match, $request);

        self::assertSame(['is required.'], $errors['requiredNullable']);
    }

    public function test_a_defaultless_nullable_field_accepts_an_explicit_null(): void
    {
        $match = $this->nullableFieldsRouter()->match('POST', '/nullable-fields');
        $request = new ServerRequest('POST', '/nullable-fields', self::JSON_HEADERS, body: json_encode(['requiredNullable' => null]));

        $response = $this->dispatcher()->dispatch($match, $request);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            ['requiredNullable' => null, 'optionalNullable' => null, 'optionalItem' => null, 'optionalItems' => null],
            json_decode((string) $response->getBody(), true),
        );
    }

    public function test_a_defaulted_nullable_scalar_accepts_both_omission_and_an_explicit_null(): void
    {
        $match = $this->nullableFieldsRouter()->match('POST', '/nullable-fields');

        $omitted = $this->dispatcher()->dispatch(
            $match,
            new ServerRequest('POST', '/nullable-fields', self::JSON_HEADERS, body: json_encode(['requiredNullable' => 'x'])),
        );
        $explicitNull = $this->dispatcher()->dispatch(
            $match,
            new ServerRequest('POST', '/nullable-fields', self::JSON_HEADERS, body: json_encode(['requiredNullable' => 'x', 'optionalNullable' => null])),
        );

        self::assertSame(200, $omitted->getStatusCode());
        self::assertSame(200, $explicitNull->getStatusCode());
        self::assertNull(json_decode((string) $omitted->getBody(), true)['optionalNullable']);
        self::assertNull(json_decode((string) $explicitNull->getBody(), true)['optionalNullable']);
    }

    public function test_a_nullable_nested_dto_accepts_both_omission_and_an_explicit_null(): void
    {
        $match = $this->nullableFieldsRouter()->match('POST', '/nullable-fields');

        $omitted = $this->dispatcher()->dispatch(
            $match,
            new ServerRequest('POST', '/nullable-fields', self::JSON_HEADERS, body: json_encode(['requiredNullable' => 'x'])),
        );
        $explicitNull = $this->dispatcher()->dispatch(
            $match,
            new ServerRequest('POST', '/nullable-fields', self::JSON_HEADERS, body: json_encode(['requiredNullable' => 'x', 'optionalItem' => null])),
        );
        $present = $this->dispatcher()->dispatch(
            $match,
            new ServerRequest('POST', '/nullable-fields', self::JSON_HEADERS, body: json_encode([
                'requiredNullable' => 'x',
                'optionalItem' => ['product' => 'widget', 'quantity' => 3],
            ])),
        );

        self::assertSame(200, $omitted->getStatusCode());
        self::assertSame(200, $explicitNull->getStatusCode());
        self::assertSame(200, $present->getStatusCode());
        self::assertNull(json_decode((string) $omitted->getBody(), true)['optionalItem']);
        self::assertNull(json_decode((string) $explicitNull->getBody(), true)['optionalItem']);
        self::assertSame(3, json_decode((string) $present->getBody(), true)['optionalItem']);
    }

    public function test_a_nullable_list_of_field_accepts_both_omission_and_an_explicit_null(): void
    {
        $match = $this->nullableFieldsRouter()->match('POST', '/nullable-fields');

        $omitted = $this->dispatcher()->dispatch(
            $match,
            new ServerRequest('POST', '/nullable-fields', self::JSON_HEADERS, body: json_encode(['requiredNullable' => 'x'])),
        );
        $explicitNull = $this->dispatcher()->dispatch(
            $match,
            new ServerRequest('POST', '/nullable-fields', self::JSON_HEADERS, body: json_encode(['requiredNullable' => 'x', 'optionalItems' => null])),
        );
        $present = $this->dispatcher()->dispatch(
            $match,
            new ServerRequest('POST', '/nullable-fields', self::JSON_HEADERS, body: json_encode([
                'requiredNullable' => 'x',
                'optionalItems' => [['product' => 'a', 'quantity' => 1], ['product' => 'b', 'quantity' => 2]],
            ])),
        );

        self::assertSame(200, $omitted->getStatusCode());
        self::assertSame(200, $explicitNull->getStatusCode());
        self::assertSame(200, $present->getStatusCode());
        self::assertNull(json_decode((string) $omitted->getBody(), true)['optionalItems']);
        self::assertNull(json_decode((string) $explicitNull->getBody(), true)['optionalItems']);
        self::assertSame(2, json_decode((string) $present->getBody(), true)['optionalItems']);
    }

    // Runtime HTTP coverage for a wrong-shaped plain-array #[Body] field
    // and the supported builtin set, through a real dispatched request,
    // not just a Hydrator unit call.

    public function test_a_wrong_shaped_plain_array_body_field_fails_validation_not_a_type_error(): void
    {
        $router = new Router();
        $router->register(PlainArrayFieldController::class);
        $match = $router->match('POST', '/plain-array-field');

        $request = new ServerRequest('POST', '/plain-array-field', self::JSON_HEADERS, body: json_encode(['tags' => 'not-an-array']));
        $errors = $this->validationFailure($match, $request);

        self::assertSame(['must be an array, string given.'], $errors['tags']);
    }

    public function test_a_correctly_shaped_plain_array_body_field_dispatches_normally(): void
    {
        $router = new Router();
        $router->register(PlainArrayFieldController::class);
        $match = $router->match('POST', '/plain-array-field');

        $request = new ServerRequest('POST', '/plain-array-field', self::JSON_HEADERS, body: json_encode(['tags' => ['a', 'b']]));
        $response = $this->dispatcher()->dispatch($match, $request);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['tags' => ['a', 'b'], 'optionalTags' => null], json_decode((string) $response->getBody(), true));
    }

    // The requested end-to-end plain *nullable* array case, distinct
    // from #[ListOf]'s own nullable-array coverage in NullableFieldsController,
    // which additionally hydrates each element as a nested DTO.

    public function test_an_omitted_nullable_plain_array_body_field_uses_its_default(): void
    {
        $router = new Router();
        $router->register(PlainArrayFieldController::class);
        $match = $router->match('POST', '/plain-array-field');

        $request = new ServerRequest('POST', '/plain-array-field', self::JSON_HEADERS, body: json_encode(['tags' => ['a']]));
        $response = $this->dispatcher()->dispatch($match, $request);

        self::assertSame(200, $response->getStatusCode());
        self::assertNull(json_decode((string) $response->getBody(), true)['optionalTags']);
    }

    public function test_an_explicit_null_for_a_nullable_plain_array_body_field_dispatches_normally(): void
    {
        $router = new Router();
        $router->register(PlainArrayFieldController::class);
        $match = $router->match('POST', '/plain-array-field');

        $request = new ServerRequest('POST', '/plain-array-field', self::JSON_HEADERS, body: json_encode(['tags' => ['a'], 'optionalTags' => null]));
        $response = $this->dispatcher()->dispatch($match, $request);

        self::assertSame(200, $response->getStatusCode());
        self::assertNull(json_decode((string) $response->getBody(), true)['optionalTags']);
    }

    public function test_a_present_nullable_plain_array_body_field_dispatches_normally(): void
    {
        $router = new Router();
        $router->register(PlainArrayFieldController::class);
        $match = $router->match('POST', '/plain-array-field');

        $request = new ServerRequest('POST', '/plain-array-field', self::JSON_HEADERS, body: json_encode([
            'tags' => ['a'],
            'optionalTags' => ['b', 'c'],
        ]));
        $response = $this->dispatcher()->dispatch($match, $request);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['b', 'c'], json_decode((string) $response->getBody(), true)['optionalTags']);
    }

    public function test_a_wrong_shaped_nullable_plain_array_body_field_fails_validation(): void
    {
        $router = new Router();
        $router->register(PlainArrayFieldController::class);
        $match = $router->match('POST', '/plain-array-field');

        $request = new ServerRequest('POST', '/plain-array-field', self::JSON_HEADERS, body: json_encode([
            'tags' => ['a'],
            'optionalTags' => ['key' => 'value'],
        ]));
        $errors = $this->validationFailure($match, $request);

        self::assertSame(['must be a JSON array, not a JSON object.'], $errors['optionalTags']);
    }

    /**
     * The real gap array_is_list() alone cannot close: a JSON object
     * whose own keys happen to look like a sequential list
     * ({"0":"a","1":"b"}) decodes to the identical PHP shape a real JSON
     * array does: array_is_list() is true for both. This can only be
     * constructed as a literal raw JSON string, deliberately: PHP's own
     * json_encode() would turn an equivalent PHP array back into a real
     * JSON array ([...]), which is exactly why this needs a real,
     * hand-written wire body rather than json_encode() of an
     * already-correct-shape PHP value, and proves the fix operates on
     * real decoded JSON bytes, not just already-flattened PHP arrays.
     */
    public function test_a_json_object_with_sequential_numeric_keys_is_still_rejected(): void
    {
        $router = new Router();
        $router->register(PlainArrayFieldController::class);
        $match = $router->match('POST', '/plain-array-field');

        $request = new ServerRequest('POST', '/plain-array-field', self::JSON_HEADERS, body: '{"tags": {"0": "a", "1": "b"}}');
        $errors = $this->validationFailure($match, $request);

        self::assertSame(['must be a JSON array, not a JSON object.'], $errors['tags']);
    }

    public function test_an_empty_json_object_is_still_rejected_for_a_plain_array_field(): void
    {
        $router = new Router();
        $router->register(PlainArrayFieldController::class);
        $match = $router->match('POST', '/plain-array-field');

        $request = new ServerRequest('POST', '/plain-array-field', self::JSON_HEADERS, body: '{"tags": {}}');
        $errors = $this->validationFailure($match, $request);

        self::assertSame(['must be a JSON array, not a JSON object.'], $errors['tags']);
    }

    /**
     * The mirror image, through the same real wire bytes: an
     * #[ObjectMap] property takes the JSON object a plain `array` one
     * refuses, `{}` included, and the controller receives it as a plain
     * PHP array.
     */
    public function test_an_object_map_field_accepts_a_real_json_object_body(): void
    {
        $router = new Router();
        $router->register(ObjectMapFieldController::class);
        $match = $router->match('POST', '/object-map-field');

        $request = new ServerRequest('POST', '/object-map-field', self::JSON_HEADERS, body: '{"name": "Alon", "meta": {"locale": "en"}}');
        $response = $this->dispatcher()->dispatch($match, $request);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['name' => 'Alon', 'meta' => ['locale' => 'en']], json_decode((string) $response->getBody(), true));
    }

    public function test_an_object_map_field_rejects_a_real_json_array_body(): void
    {
        $router = new Router();
        $router->register(ObjectMapFieldController::class);
        $match = $router->match('POST', '/object-map-field');

        $request = new ServerRequest('POST', '/object-map-field', self::JSON_HEADERS, body: '{"name": "Alon", "meta": []}');
        $errors = $this->validationFailure($match, $request);

        self::assertSame(['must be a JSON object, not a JSON array.'], $errors['meta']);
    }

    /**
     * A #[ListOf] element is genuinely expected to be an object (a
     * nested DTO), which proves the JsonObject unwrap in hydrateListItem()
     * actually hydrates it, through a real request with real JSON bytes,
     * rather than passing the raw marker through unchanged.
     */
    public function test_a_real_json_object_list_element_still_hydrates_as_a_nested_dto(): void
    {
        $router = new Router();
        $router->register(OrderItemsController::class);
        $match = $router->match('POST', '/orders-with-items');

        $request = new ServerRequest('POST', '/orders-with-items', self::JSON_HEADERS, body: '{"customerName": "Alon", "items": [{"product": "widget", "quantity": 3}]}');
        $response = $this->dispatcher()->dispatch($match, $request);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame(
            ['customerName' => 'Alon', 'items' => [['product' => 'widget', 'quantity' => 3]]],
            json_decode((string) $response->getBody(), true),
        );
    }

    /**
     * mixed must never leak a JsonObject wrapper to application code:
     * a real JSON object value for a mixed-typed field arrives as the
     * plain nested array it always did, through a real dispatched
     * request with real JSON bytes.
     */
    public function test_a_real_json_object_for_a_mixed_typed_field_is_unwrapped_to_a_plain_array(): void
    {
        $router = new Router();
        $router->register(BuiltinCoverageController::class);
        $match = $router->match('POST', '/builtin-coverage');

        $request = new ServerRequest('POST', '/builtin-coverage', self::JSON_HEADERS, body: '{"tags": [], "items": [], "note": {"nested": "value"}}');
        $response = $this->dispatcher()->dispatch($match, $request);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['nested' => 'value'], json_decode((string) $response->getBody(), true)['note']);
    }

    // A form-encoded #[Body] shares its DTO class with the JSON-body path
    // (the same field can arrive either way depending on the client's own
    // Content-Type), so a `bool`-typed field gets the identical
    // "true"/"false" literal normalization #[Query]/path already has,
    // scoped to form-encoded requests so a JSON request for the same DTO
    // class still rejects a wrong-shaped value. See "Form-encoded
    // and multipart bodies get the raw-string rules too" in
    // routing-validation.md.

    public function test_a_form_encoded_boolean_field_accepts_the_string_true_spelling(): void
    {
        $response = $this->formEncodedFlag('true');

        self::assertSame(200, $response->getStatusCode());
        self::assertTrue(json_decode((string) $response->getBody(), true)['flag']);
    }

    public function test_a_form_encoded_boolean_field_accepts_the_string_false_spelling(): void
    {
        $response = $this->formEncodedFlag('false');

        self::assertSame(200, $response->getStatusCode());
        self::assertFalse(json_decode((string) $response->getBody(), true)['flag']);
    }

    /**
     * A spelling that is neither the normalized "true"/"false" form nor
     * the raw PHP literal still fails; the normalization narrows the
     * accepted spellings rather than making the check pass once form
     * encoding is involved at all.
     */
    public function test_a_form_encoded_boolean_field_still_rejects_a_spelling_that_is_neither_convention(): void
    {
        $errors = $this->failedDispatch(fn (): ResponseInterface => $this->formEncodedFlag('yes'))->grouped();

        self::assertSame(['must be a boolean, string given.'], $errors['flag']);
    }

    /**
     * The identical DTO class over a real JSON body on the same route:
     * the JSON *string* "true" (as opposed to the JSON boolean literal)
     * is still rejected, so the form-encoded normalization above is
     * scoped to a form-encoded request.
     */
    public function test_a_json_body_still_rejects_the_string_true_for_a_boolean_field(): void
    {
        $router = new Router();
        $router->register(BuiltinCoverageController::class);
        $match = $router->match('POST', '/builtin-coverage');

        $request = new ServerRequest('POST', '/builtin-coverage', self::JSON_HEADERS, body: '{"tags": [], "items": [], "flag": "true"}');
        $errors = $this->validationFailure($match, $request);

        self::assertSame(['must be a boolean, string given.'], $errors['flag']);
    }

    // The same #[Body] DTO class binds either encoding on the same
    // route, so the source is the request's own: the numeric string an
    // int field takes over a form body is a violation over a JSON one,
    // where the published schema says `{"type": "integer"}`. Proven on a
    // #[ListOf] element, so it also shows the source reaching a nested
    // DTO's own fields rather than stopping at the top level.

    public function test_a_json_body_rejects_a_numeric_string_for_an_int_field(): void
    {
        $router = new Router();
        $router->register(OrderItemsController::class);
        $match = $router->match('POST', '/orders-with-items');

        $request = new ServerRequest('POST', '/orders-with-items', self::JSON_HEADERS, body: '{"customerName": "Alon", "items": [{"product": "widget", "quantity": "3"}]}');
        $violations = $this->failedDispatch(
            fn (): ResponseInterface => $this->dispatcher()->dispatch($match, $request),
        )->violations;

        self::assertCount(1, $violations);
        self::assertSame(['items', 0, 'quantity'], $violations[0]->path);
        self::assertSame('type_mismatch', $violations[0]->code);
        self::assertSame(['expected' => 'integer', 'given' => 'string'], $violations[0]->parameters);
    }

    public function test_a_form_encoded_body_binds_a_numeric_string_for_the_same_int_field(): void
    {
        $router = new Router();
        $router->register(OrderItemsController::class);
        $match = $router->match('POST', '/orders-with-items');

        $request = (new ServerRequest('POST', '/orders-with-items'))
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
            ->withParsedBody(['customerName' => 'Alon', 'items' => [['product' => 'widget', 'quantity' => '3']]]);
        $response = $this->dispatcher()->dispatch($match, $request);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame(
            ['customerName' => 'Alon', 'items' => [['product' => 'widget', 'quantity' => 3]]],
            json_decode((string) $response->getBody(), true),
        );
    }

    private function formEncodedFlag(string $spelling): ResponseInterface
    {
        $router = new Router();
        $router->register(BuiltinCoverageController::class);
        $match = $router->match('POST', '/builtin-coverage');

        $request = (new ServerRequest('POST', '/builtin-coverage'))
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
            ->withParsedBody(['tags' => [], 'items' => [], 'flag' => $spelling]);

        return $this->dispatcher()->dispatch($match, $request);
    }

    /**
     * The array/iterable/mixed categories through a real dispatched
     * request: a correct payload succeeds across all three in one call,
     * and a single wrong-shaped field still reports only its own error.
     */
    public function test_a_correct_payload_across_every_supported_builtin_category_dispatches_normally(): void
    {
        $router = new Router();
        $router->register(BuiltinCoverageController::class);
        $match = $router->match('POST', '/builtin-coverage');

        $request = new ServerRequest('POST', '/builtin-coverage', self::JSON_HEADERS, body: json_encode([
            'tags' => ['a', 'b'],
            'items' => ['c'],
            'note' => 42,
        ]));
        $response = $this->dispatcher()->dispatch($match, $request);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            ['tags' => ['a', 'b'], 'items' => ['c'], 'note' => 42, 'flag' => false],
            json_decode((string) $response->getBody(), true),
        );
    }

    public function test_a_wrong_shaped_iterable_body_field_fails_validation_alongside_a_correct_payload(): void
    {
        $router = new Router();
        $router->register(BuiltinCoverageController::class);
        $match = $router->match('POST', '/builtin-coverage');

        $request = new ServerRequest('POST', '/builtin-coverage', self::JSON_HEADERS, body: json_encode([
            'tags' => [],
            'items' => 'nope',
        ]));
        $errors = $this->validationFailure($match, $request);

        self::assertSame(['must be an array, string given.'], $errors['items']);
    }

    // A #[Query]/path value is a raw string, never an already-decoded JSON
    // value the way a #[Body] field's is; the shared type-mismatch check
    // is identical, but the value reaching it is normalized by source
    // first. Proven here through real dispatched requests.

    public function test_a_query_boolean_accepts_the_openapi_documented_true_spelling(): void
    {
        $response = $this->queryFlag('true');

        self::assertSame(200, $response->getStatusCode());
        self::assertTrue(json_decode((string) $response->getBody(), true)['flag']);
    }

    public function test_a_query_boolean_accepts_the_openapi_documented_false_spelling(): void
    {
        $response = $this->queryFlag('false');

        self::assertSame(200, $response->getStatusCode());
        self::assertFalse(json_decode((string) $response->getBody(), true)['flag']);
    }

    public function test_a_query_boolean_still_accepts_the_pre_existing_one_zero_spelling(): void
    {
        $response = $this->queryFlag('0');

        self::assertSame(200, $response->getStatusCode());
        self::assertFalse(json_decode((string) $response->getBody(), true)['flag']);
    }

    public function test_a_query_boolean_rejects_a_spelling_that_is_neither_convention(): void
    {
        $errors = $this->failedDispatch(fn (): ResponseInterface => $this->queryFlag('yes'))->grouped();

        self::assertSame(['must be a boolean, string given.'], $errors['flag']);
    }

    public function test_an_omitted_query_boolean_uses_its_default(): void
    {
        $router = new Router();
        $router->register(QueryLiteralController::class);
        $match = $router->match('GET', '/query-literals');

        $response = $this->dispatcher()->dispatch($match, new ServerRequest('GET', '/query-literals'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['flag' => false], json_decode((string) $response->getBody(), true));
    }

    private function queryFlag(string $spelling): ResponseInterface
    {
        $router = new Router();
        $router->register(QueryLiteralController::class);
        $match = $router->match('GET', '/query-literals');

        $request = (new ServerRequest('GET', '/query-literals'))->withQueryParams(['flag' => $spelling]);

        return $this->dispatcher()->dispatch($match, $request);
    }

    // --- Backed enums on a #[Query] or path parameter ---

    public function test_a_string_backed_and_an_int_backed_enum_query_parameter_bind_their_cases(): void
    {
        $response = $this->enumQuery('/enum-query', ['direction' => 'desc', 'priority' => '3']);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['direction' => 'desc', 'priority' => 3], json_decode((string) $response->getBody(), true));
    }

    public function test_a_backed_enum_path_parameter_binds_its_case(): void
    {
        $router = new Router();
        $router->register(EnumParameterController::class);

        $response = $this->dispatcher()->dispatch(
            $router->match('GET', '/enum-path/asc'),
            new ServerRequest('GET', '/enum-path/asc'),
        );

        self::assertSame(['direction' => 'asc'], json_decode((string) $response->getBody(), true));
    }

    /**
     * Text naming no case is a closed-set violation carrying the enum's
     * own backing values, exactly as a #[Body] DTO's enum field reports
     * it, never a TypeError raised as the controller is invoked.
     */
    public function test_a_query_value_naming_no_enum_case_is_a_validation_violation(): void
    {
        try {
            $this->enumQuery('/enum-query', ['direction' => 'sideways', 'priority' => '1']);
            self::fail('binding must fail');
        } catch (ValidationException $e) {
            $violations = $e->violations;
        }

        self::assertCount(1, $violations);
        self::assertSame(['direction'], $violations[0]->path);
        self::assertSame('enum_case', $violations[0]->code);
        self::assertSame(['choices' => ['asc', 'desc']], $violations[0]->parameters);
    }

    /**
     * An int-backed enum resolves its wire text as an integer first, so
     * text that is no integer at all fails as the ordinary
     * not-an-integer violation rather than as an unknown case: the
     * value never named a case of anything.
     */
    public function test_malformed_text_for_an_int_backed_enum_query_parameter_is_not_an_enum_case_failure(): void
    {
        try {
            $this->enumQuery('/enum-query', ['direction' => 'asc', 'priority' => 'urgent']);
            self::fail('binding must fail');
        } catch (ValidationException $e) {
            $violations = $e->violations;
        }

        self::assertCount(1, $violations);
        self::assertSame(['priority'], $violations[0]->path);
        self::assertSame('not_an_integer', $violations[0]->code);
    }

    public function test_a_missing_nullable_enum_query_parameter_binds_null(): void
    {
        $response = $this->enumQuery('/enum-query-nullable', []);

        self::assertSame(['direction' => null], json_decode((string) $response->getBody(), true));
    }

    public function test_a_missing_defaulted_enum_query_parameter_binds_its_default_case(): void
    {
        $response = $this->enumQuery('/enum-query-default', []);

        self::assertSame(['direction' => 'asc'], json_decode((string) $response->getBody(), true));
    }

    /**
     * A unit enum's cases have no backing value, so no query string can
     * name one, so it is rejected at the same `Router::register()` boundary
     * every other unsatisfiable declaration is, rather than admitted
     * with no scalar type and left to explode at invocation.
     */
    public function test_a_unit_enum_query_parameter_is_rejected_at_registration(): void
    {
        $router = new Router();

        $this->expectException(UnresolvableParameterException::class);
        $this->expectExceptionMessage('only a backed enum');

        $router->register(UnitEnumQueryController::class);
    }

    public function test_an_arbitrary_class_typed_query_parameter_is_rejected_at_registration(): void
    {
        $router = new Router();

        $this->expectException(UnresolvableParameterException::class);
        $this->expectExceptionMessage('filter');

        $router->register(ClassTypedQueryController::class);
    }

    public function test_an_enum_query_parameters_plan_carries_the_enum_and_its_backing_type(): void
    {
        $router = new Router();
        $router->register(EnumParameterController::class);

        $plan = Dispatcher::derivePlan(
            new \ReflectionMethod(EnumParameterController::class, 'show'),
            $router->match('GET', '/enum-query')->route,
        );

        self::assertSame(SortDirection::class, $plan[0]['enumClass']);
        self::assertSame('string', $plan[0]['scalarType']);
        self::assertSame(Priority::class, $plan[1]['enumClass']);
        self::assertSame('int', $plan[1]['scalarType']);
    }

    /**
     * @param array<string, string> $query
     */
    private function enumQuery(string $path, array $query): ResponseInterface
    {
        $router = new Router();
        $router->register(EnumParameterController::class);

        return $this->dispatcher()->dispatch(
            $router->match('GET', $path),
            (new ServerRequest('GET', $path))->withQueryParams($query),
        );
    }

    /**
     * A query or path value carries text only, so a parameter typed
     * outside Hydrator::SUPPORTED_BUILTIN_TYPES is rejected at
     * register() itself, the boundary every route passes through
     * regardless of deployment shape (live discovery, or
     * Kinetis\Cache\Compiler's AOT build, which discovers routes through
     * this same call), rather than deferred to a first dispatch that
     * could never succeed.
     */
    public function test_an_unsupported_builtin_query_parameter_is_rejected_at_registration(): void
    {
        $router = new Router();

        $this->expectException(UnresolvableParameterException::class);
        $this->expectExceptionMessage('marker');

        $router->register(UnsupportedQueryTypeController::class);
    }

    public function test_an_unsupported_builtin_path_parameter_is_rejected_at_registration(): void
    {
        $router = new Router();

        $this->expectException(UnresolvableParameterException::class);
        $this->expectExceptionMessage('marker');

        $router->register(UnsupportedPathTypeController::class);
    }

    /**
     * The presence union `T|Absent` is a DTO constructor field's
     * contract, filled from a JSON member that is either there or not. A
     * query key has no such member (an absent one is already answered by
     * the parameter's own default), so the declaration is rejected at the
     * same registration boundary rather than quietly binding like
     * `mixed`, which its own published schema would contradict.
     */
    public function test_a_presence_union_query_parameter_is_rejected_at_registration(): void
    {
        $router = new Router();

        $this->expectException(UnresolvableParameterException::class);
        $this->expectExceptionMessage('union or intersection type');

        $router->register(PresenceUnionQueryController::class);
    }

    public function test_a_union_typed_path_parameter_is_rejected_at_registration(): void
    {
        $router = new Router();

        $this->expectException(UnresolvableParameterException::class);
        $this->expectExceptionMessage('union or intersection type');

        $router->register(UnionPathTypeController::class);
    }

    /**
     * A route placeholder always captures one string: an
     * array/iterable-typed path parameter can never be satisfied by any
     * request, unlike a #[Query] array. Rejected the same way, at
     * registration.
     */
    public function test_an_array_typed_path_parameter_is_rejected_at_registration(): void
    {
        $router = new Router();

        $this->expectException(UnresolvableParameterException::class);
        $this->expectExceptionMessage('tags');

        $router->register(ImpossiblePathArrayController::class);
    }

    // An array/iterable-typed #[Query] parameter is bound from the
    // repeated-key wire form, `?tags=a&tags=b`, the OpenAPI spec's own
    // default array serialization, and the one form that satisfies it.
    // PSR-7's getQueryParams() (built from PHP's native parse_str())
    // cannot represent that form at all, so every check below dispatches
    // a real request built from a raw URI query string rather than
    // seeding withQueryParams() with an already-shaped PHP array.

    public function test_a_query_array_parameter_accepts_the_openapi_standard_repeated_key_form(): void
    {
        $router = new Router();
        $router->register(TagSearchController::class);
        $match = $router->match('GET', '/tag-search');

        $request = new ServerRequest('GET', '/tag-search?tags=a&tags=b');
        $response = $this->dispatcher()->dispatch($match, $request);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['tags' => ['a', 'b']], json_decode((string) $response->getBody(), true));
    }

    public function test_a_single_repeated_key_query_array_value_still_becomes_a_one_element_list(): void
    {
        $router = new Router();
        $router->register(TagSearchController::class);
        $match = $router->match('GET', '/tag-search');

        $request = new ServerRequest('GET', '/tag-search?tags=solo');
        $response = $this->dispatcher()->dispatch($match, $request);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['tags' => ['solo']], json_decode((string) $response->getBody(), true));
    }

    /**
     * PHP's bracket spelling sends a different key (the name on the
     * wire is `tags[]`, not `tags`), so it satisfies no #[Query('tags')]
     * parameter: the value is missing, and the parameter's own default
     * is what the controller sees, exactly as for a request that never
     * mentioned the key at all.
     */
    public function test_a_bracketed_query_key_does_not_satisfy_an_array_query_parameter(): void
    {
        $router = new Router();
        $router->register(TagSearchController::class);
        $match = $router->match('GET', '/tag-search');

        $request = new ServerRequest('GET', '/tag-search?tags%5B%5D=a&tags%5B%5D=b');
        $response = $this->dispatcher()->dispatch($match, $request);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['tags' => []], json_decode((string) $response->getBody(), true));
    }

    /**
     * The same rejection with nothing to fall back on: a defaultless
     * array #[Query] parameter given only the bracket spelling fails
     * validation as an absent required value, rather than binding the
     * PHP array parse_str() would have built from it.
     */
    public function test_a_bracketed_query_key_leaves_a_required_array_query_parameter_missing(): void
    {
        $router = new Router();
        $router->register(RequiredTagSearchController::class);
        $match = $router->match('GET', '/required-tag-search');

        $request = new ServerRequest('GET', '/required-tag-search?tags%5B%5D=a');
        $errors = $this->validationFailure($match, $request);

        self::assertSame(['is required.'], $errors['tags']);
    }

    public function test_an_omitted_query_array_parameter_uses_its_default(): void
    {
        $router = new Router();
        $router->register(TagSearchController::class);
        $match = $router->match('GET', '/tag-search');

        $response = $this->dispatcher()->dispatch($match, new ServerRequest('GET', '/tag-search'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['tags' => []], json_decode((string) $response->getBody(), true));
    }

    // --- A binding plan captures a parameter's default once and reuses
    // it for every later request, so only a value PHP would have rebuilt
    // identically each time can be captured. ---

    /**
     * Rejected at register() (the boundary every route passes through
     * regardless of deployment shape, the same one the impossible
     * #[Query]/path declarations above are caught at), so a live worker
     * and Kinetis\Cache\Compiler's own AOT build fail on this
     * declaration identically, rather than one of them shipping a route
     * that hands every request the first request's DateTimeImmutable.
     */
    public function test_a_parameter_default_that_constructs_an_object_is_rejected_at_registration(): void
    {
        $router = new Router();

        $this->expectException(UnsupportedDefaultValueException::class);
        $this->expectExceptionMessage('ObjectDefaultParameterController::index(), parameter "$since"');
        $this->expectExceptionMessage('DateTimeImmutable');

        $router->register(ObjectDefaultParameterController::class);
    }

    /**
     * The enum-case exception, in the plan a route actually dispatches
     * through: a case is a process-wide singleton, so the captured value
     * is the one PHP would have evaluated for every request.
     */
    public function test_an_enum_case_default_is_captured_into_the_binding_plan(): void
    {
        $router = new Router();
        $router->register(EnumDefaultParameterController::class);

        $plan = Dispatcher::derivePlan(
            new \ReflectionMethod(EnumDefaultParameterController::class, 'index'),
            $router->match('GET', '/sorted')->route,
        );

        self::assertTrue($plan[0]['hasDefault']);
        self::assertSame(SortDirection::Descending, $plan[0]['defaultValue']);
    }

    private function rootedRouter(): Router
    {
        $router = new Router();
        $router->register(RootedBodyController::class);

        return $router;
    }

    public function test_a_rooted_body_hydrates_its_dto_from_the_named_top_level_member(): void
    {
        $match = $this->rootedRouter()->match('POST', '/rooted/users');
        $request = new ServerRequest('POST', '/rooted/users', self::JSON_HEADERS, body: json_encode([
            'user' => ['name' => 'Alon', 'email' => 'alon@example.com'],
        ]));

        $response = $this->dispatcher()->dispatch($match, $request);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame(['name' => 'Alon', 'email' => 'alon@example.com'], json_decode((string) $response->getBody(), true));
    }

    /**
     * The derived plan carries the attribute's root. Dispatching the same
     * route through a plan naming a different root is what proves the
     * compiled entry, and not live reflection, chooses the member.
     */
    public function test_a_compiled_plan_selects_the_root_it_carries(): void
    {
        $match = $this->rootedRouter()->match('POST', '/rooted/users');
        $plan = Dispatcher::derivePlan(new \ReflectionMethod(RootedBodyController::class, 'store'), $match->route);

        self::assertSame(
            [['name' => 'user', 'source' => 'body', 'dtoClass' => CreateUserRequest::class, 'bodyRoot' => 'user', 'scalarType' => null, 'enumClass' => null, 'hasDefault' => false, 'defaultValue' => null, 'allowsNull' => false, 'constraints' => []]],
            $plan,
        );

        $app = new AppScope();
        $app->boot();
        $key = RootedBodyController::class . '::store';
        $hydrationPlans = [CreateUserRequest::class => Hydrator::compilePlan(CreateUserRequest::class)];
        $user = ['name' => 'Alon', 'email' => 'alon@example.com'];

        $compiled = new Dispatcher($app, [$key => $plan], $hydrationPlans)->dispatch(
            $match,
            new ServerRequest('POST', '/rooted/users', self::JSON_HEADERS, body: json_encode(['user' => $user])),
        );

        self::assertSame($user, json_decode((string) $compiled->getBody(), true));

        $plan[0]['bodyRoot'] = 'account';
        $renamed = new Dispatcher($app, [$key => $plan], $hydrationPlans)->dispatch(
            $match,
            new ServerRequest('POST', '/rooted/users', self::JSON_HEADERS, body: json_encode(['account' => $user])),
        );

        self::assertSame($user, json_decode((string) $renamed->getBody(), true));
    }

    /**
     * @param list<array{list<string|int>, string}> $expected
     */
    #[DataProvider('rootedJsonFailures')]
    public function test_a_rooted_json_body_reports_each_failure_at_its_own_path(string $body, array $expected): void
    {
        $match = $this->rootedRouter()->match('POST', '/rooted/users');
        $request = new ServerRequest('POST', '/rooted/users', self::JSON_HEADERS, body: $body);

        $failure = $this->failedDispatch(fn (): ResponseInterface => $this->dispatcher()->dispatch($match, $request));

        self::assertSame(
            $expected,
            array_map(static fn ($violation): array => [$violation->path, $violation->code], $failure->violations),
        );
    }

    /**
     * @return iterable<string, array{string, list<array{list<string|int>, string}>}>
     */
    public static function rootedJsonFailures(): iterable
    {
        $user = '{"name": "Alon", "email": "alon@example.com"}';

        yield 'a blank body' => ['', [[['user'], 'required']]];
        yield 'an absent root beside another member' => ['{"account": ' . $user . '}', [[['user'], 'required'], [['account'], 'unexpected_field']]];
        yield 'an explicit null' => ['{"user": null}', [[['user'], 'null_not_allowed']]];
        yield 'a JSON scalar' => ['{"user": "Alon"}', [[['user'], 'type_mismatch']]];
        yield 'a JSON list' => ['{"user": []}', [[['user'], 'not_a_json_object']]];
        yield 'a nested invalid field' => ['{"user": {"name": "Alon"}}', [[['user', 'email'], 'required']]];
        yield 'a nested unknown member' => ['{"user": {"name": "Alon", "email": "alon@example.com", "nmae": 1}}', [[['user', 'nmae'], 'unexpected_field']]];
        yield 'an outer sibling' => ['{"user": ' . $user . ', "meta": 1}', [[['meta'], 'unexpected_field']]];
        yield 'an outer sibling sent before a failing root' => ['{"meta": 1, "user": {"name": "Alon"}}', [[['user', 'email'], 'required'], [['meta'], 'unexpected_field']]];
    }

    #[DataProvider('malformedRootedDocuments')]
    public function test_a_rooted_body_still_refuses_a_malformed_or_non_object_document_with_400(string $body): void
    {
        $match = $this->rootedRouter()->match('POST', '/rooted/users');
        $request = new ServerRequest('POST', '/rooted/users', self::JSON_HEADERS, body: $body);

        $response = $this->dispatcher()->dispatch($match, $request);

        self::assertSame(400, $response->getStatusCode());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformedRootedDocuments(): iterable
    {
        yield 'malformed JSON' => ['{"user": '];
        yield 'a top-level list' => ['[{"user": {"name": "Alon", "email": "alon@example.com"}}]'];
    }

    /**
     * A form body stays open around its root, as it does inside a DTO: a
     * CSRF token beside the root is not a member of the DTO.
     */
    public function test_a_rooted_form_body_hydrates_and_allows_an_unrelated_top_level_member(): void
    {
        $match = $this->rootedRouter()->match('POST', '/rooted/users');
        $request = (new ServerRequest('POST', '/rooted/users'))
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
            ->withParsedBody(['_token' => 'csrf', 'user' => ['name' => 'Alon', 'email' => 'alon@example.com']]);

        $response = $this->dispatcher()->dispatch($match, $request);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame(['name' => 'Alon', 'email' => 'alon@example.com'], json_decode((string) $response->getBody(), true));
    }

    public function test_a_rooted_multipart_body_selects_its_root_after_uploads_are_merged(): void
    {
        $match = $this->rootedRouter()->match('POST', '/rooted/avatars');
        $avatar = new UploadedFile(Stream::create('x'), 1, UPLOAD_ERR_OK, 'avatar.png', 'image/png');
        $request = (new ServerRequest('POST', '/rooted/avatars'))
            ->withHeader('Content-Type', 'multipart/form-data; boundary=----WebKitFormBoundary')
            ->withParsedBody(['profile' => ['name' => 'Alon']])
            ->withUploadedFiles(['profile' => ['avatar' => $avatar]]);

        $response = $this->dispatcher()->dispatch($match, $request);

        self::assertSame(['name' => 'Alon', 'filename' => 'avatar.png'], json_decode((string) $response->getBody(), true));
    }

    public function test_a_second_body_parameter_is_rejected_at_registration(): void
    {
        $this->expectException(UnresolvableParameterException::class);
        $this->expectExceptionMessage('Controller parameter "$author" is a second #[Body] parameter: "$article" already binds the request body');

        (new Router())->register(SecondBodyParameterController::class);
    }

    public function test_an_empty_body_root_is_rejected_at_registration(): void
    {
        $this->expectException(UnresolvableParameterException::class);
        $this->expectExceptionMessage('Controller parameter "$article" declares #[Body] with an empty root.');

        (new Router())->register(EmptyBodyRootController::class);
    }
}
