<?php

declare(strict_types=1);

namespace Kinetis\Tests\OpenApi;

use Kinetis\Http\Routing\Router;
use Kinetis\OpenApi\OpenApiGenerator;
use Kinetis\Tests\Http\Fixtures\BuiltinCoverageController;
use Kinetis\Tests\Http\Fixtures\ConstrainedRouteController;
use Kinetis\Tests\Http\Fixtures\ConstrainedParametersController;
use Kinetis\Tests\Http\Fixtures\EnumParameterController;
use Kinetis\Tests\Http\Fixtures\HiddenController;
use Kinetis\Tests\Http\Fixtures\NullableFieldsController;
use Kinetis\Tests\Http\Fixtures\OrderController;
use Kinetis\Tests\Http\Fixtures\OrderItemsController;
use Kinetis\Tests\Http\Fixtures\PaginatedOrderController;
use Kinetis\Tests\Http\Fixtures\PlainArrayFieldController;
use Kinetis\Tests\Http\Fixtures\QueryMethodController;
use Kinetis\Tests\Http\Fixtures\ResponseBodyController;
use Kinetis\Tests\Http\Fixtures\RootedBodyController;
use Kinetis\Tests\Http\Fixtures\SameStatusResponseController;
use Kinetis\Tests\Http\Fixtures\UndescribableResponseBodyController;
use Kinetis\Tests\Http\Fixtures\UploadBindingController;
use Kinetis\Tests\Http\Fixtures\UploadController;
use Kinetis\Tests\Http\Fixtures\UserController;
use Kinetis\Tests\Reflection\Fixtures\HiddenChildOfRoutedBase;
use Kinetis\Validation\Exception\JsonSchemaException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Fixtures/global_namespace_dto.php';

final class OpenApiGeneratorTest extends TestCase
{
    private function generate(): array
    {
        $router = new Router();
        $router->register(UserController::class);

        return (new OpenApiGenerator($router))->generate();
    }

    private function generateWithOrders(): array
    {
        $router = new Router();
        $router->register(UserController::class);
        $router->register(OrderController::class);

        return (new OpenApiGenerator($router))->generate();
    }

    /**
     * A class in the global namespace has no separator to split on, and
     * the naive offset arithmetic that finds one used to drop the first
     * character: `GlobalNamespaceDto` became `lobalNamespaceDto`, a
     * schema name silently unlike the class it describes.
     */
    public function test_a_dto_in_the_global_namespace_keeps_its_whole_name(): void
    {
        $router = new Router();
        $router->register(\GlobalNamespaceController::class);
        $spec = (new OpenApiGenerator($router))->generate();

        self::assertArrayHasKey('GlobalNamespaceDto', $spec['components']['schemas']);
        self::assertSame(
            ['$ref' => '#/components/schemas/GlobalNamespaceDto'],
            $spec['paths']['/global-dto']['get']['responses']['200']['content']['application/json']['schema'],
        );
    }

    /**
     * OpenAPI 3.2 keys a QUERY operation as `query`. An explicit HEAD
     * route is a `head` operation; HEAD a GET route answers is not one.
     */
    public function test_a_query_route_is_a_query_operation_and_only_an_explicit_head_route_is_a_head_operation(): void
    {
        $router = new Router();
        $router->register(QueryMethodController::class);
        $spec = (new OpenApiGenerator($router))->generate();

        self::assertSame('3.2.0', $spec['openapi']);
        self::assertSame(['query'], array_keys($spec['paths']['/users/search']));
        self::assertSame(
            ['$ref' => '#/components/schemas/CreateUserRequest'],
            $spec['paths']['/users/search']['query']['requestBody']['content']['application/json']['schema'],
        );
        self::assertEqualsCanonicalizing(['get', 'head'], array_keys($spec['paths']['/reports']));
        self::assertSame(['get'], array_keys($spec['paths']['/archive']));
    }

    public function test_generates_a_path_entry_for_every_registered_route(): void
    {
        $spec = $this->generate();

        self::assertArrayHasKey('/users', $spec['paths']);
        self::assertArrayHasKey('post', $spec['paths']['/users']);
        self::assertArrayHasKey('get', $spec['paths']['/users']);
        self::assertArrayHasKey('/users/{id}', $spec['paths']);
        self::assertArrayHasKey('/users/{id}/status', $spec['paths']);
    }

    public function test_describes_a_body_bound_dto_as_a_dollar_ref_into_components_schemas(): void
    {
        $spec = $this->generate();

        $ref = $spec['paths']['/users']['post']['requestBody']['content']['application/json']['schema'];
        self::assertSame(['$ref' => '#/components/schemas/CreateUserRequest'], $ref);

        $schema = $spec['components']['schemas']['CreateUserRequest'];
        self::assertSame('object', $schema['type']);
        self::assertSame(['name', 'email'], $schema['required']);
        self::assertSame(3, $schema['properties']['name']['minLength']);
        self::assertSame('email', $schema['properties']['email']['format']);
    }

    public function test_describes_the_default_responses_schema_from_the_controller_methods_return_type(): void
    {
        $spec = $this->generate();

        $ref = $spec['paths']['/users']['post']['responses']['201']['content']['application/json']['schema'];
        self::assertSame(['$ref' => '#/components/schemas/UserResponse'], $ref);

        $schema = $spec['components']['schemas']['UserResponse'];
        self::assertSame(['name', 'email'], $schema['required']);
    }

    public function test_a_union_return_type_with_no_schema_producing_member_gets_no_response_content(): void
    {
        $spec = $this->generate();

        // showOrNotFound(): ResponseInterface|array; neither member has a
        // fixed shape reflection alone can recover, so the 200 response
        // stays description-only, exactly like before this feature existed.
        self::assertArrayNotHasKey('content', $spec['paths']['/users/{id}/maybe']['get']['responses']['200']);
    }

    public function test_a_plain_array_return_type_gets_no_response_content(): void
    {
        $spec = $this->generate();

        self::assertArrayNotHasKey('content', $spec['paths']['/users']['get']['responses']['200']);
    }

    public function test_a_nested_dtos_property_is_itself_a_dollar_ref_not_inlined(): void
    {
        $spec = $this->generateWithOrders();

        $requestSchema = $spec['components']['schemas']['CreateOrderRequest'];
        self::assertSame(
            ['$ref' => '#/components/schemas/Address'],
            $requestSchema['properties']['shippingAddress'],
        );

        $addressSchema = $spec['components']['schemas']['Address'];
        self::assertSame('object', $addressSchema['type']);
        self::assertSame(3, $addressSchema['properties']['street']['minLength']);
    }

    public function test_the_same_nested_dto_reached_from_two_different_schemas_dedupes_to_one_entry(): void
    {
        $spec = $this->generateWithOrders();

        // Address is reachable both from CreateOrderRequest (the request
        // body) and OrderResponse (the response, via the return type);
        // both must point at the exact same components/schemas entry.
        $requestRef = $spec['components']['schemas']['CreateOrderRequest']['properties']['shippingAddress'];
        $responseRef = $spec['components']['schemas']['OrderResponse']['properties']['shippingAddress'];

        self::assertSame(['$ref' => '#/components/schemas/Address'], $requestRef);
        self::assertSame($requestRef, $responseRef);
        self::assertCount(1, array_filter(array_keys($spec['components']['schemas']), static fn ($name) => $name === 'Address'));
    }

    public function test_describes_query_parameters_as_optional_when_they_have_defaults(): void
    {
        $spec = $this->generate();

        $parameters = $spec['paths']['/users']['get']['parameters'];
        $byName = array_column($parameters, null, 'name');

        self::assertSame('query', $byName['page']['in']);
        self::assertFalse($byName['page']['required']);
        self::assertSame('integer', $byName['page']['schema']['type']);
    }

    public function test_describes_path_parameters_as_required(): void
    {
        $spec = $this->generate();

        $parameters = $spec['paths']['/users/{id}']['get']['parameters'];

        self::assertSame('id', $parameters[0]['name']);
        self::assertSame('path', $parameters[0]['in']);
        self::assertTrue($parameters[0]['required']);
        self::assertSame('integer', $parameters[0]['schema']['type']);
    }

    public function test_a_query_parameters_constraint_is_reflected_in_its_schema(): void
    {
        $router = new Router();
        $router->register(ConstrainedParametersController::class);
        $spec = (new OpenApiGenerator($router))->generate();

        $parameters = $spec['paths']['/probe']['get']['parameters'];
        $byName = array_column($parameters, null, 'name');

        self::assertSame('integer', $byName['page']['schema']['type']);
        self::assertSame(0, $byName['page']['schema']['exclusiveMinimum']);
        self::assertSame(['asc', 'desc'], $byName['sort']['schema']['enum']);
    }

    public function test_a_path_parameter_length_bound_reaches_its_schema_while_its_regex_does_not(): void
    {
        $router = new Router();
        $router->register(ConstrainedParametersController::class);
        $spec = (new OpenApiGenerator($router))->generate();

        $parameters = $spec['paths']['/items/{code}']['get']['parameters'];

        self::assertSame('code', $parameters[0]['name']);
        self::assertSame('string', $parameters[0]['schema']['type']);
        self::assertSame(3, $parameters[0]['schema']['minLength']);
        self::assertArrayNotHasKey('pattern', $parameters[0]['schema']);
    }

    /**
     * A route constraint is PCRE2 and decides routing, not the value's
     * JSON Schema: it is published verbatim on the Parameter Object, and
     * the schema stays whatever the controller parameter declares.
     */
    public function test_a_constrained_path_parameter_carries_the_route_constraint_extension(): void
    {
        $router = new Router();
        $router->register(ConstrainedRouteController::class);
        $spec = (new OpenApiGenerator($router))->generate();

        $byName = array_column($spec['paths']['/archives/{year}/{slug}']['get']['parameters'], null, 'name');

        self::assertSame(
            [
                'name' => 'year',
                'in' => 'path',
                'required' => true,
                'schema' => ['type' => 'integer'],
                'x-kinetis-route-constraint' => ['dialect' => 'pcre2', 'fragment' => '\d{4}'],
            ],
            $byName['year'],
        );
        self::assertSame(['name' => 'slug', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']], $byName['slug']);
    }

    public function test_a_slash_spanning_constraint_is_published_the_same_way(): void
    {
        $router = new Router();
        $router->register(ConstrainedRouteController::class);
        $spec = (new OpenApiGenerator($router))->generate();

        $parameter = $spec['paths']['/files/{path}']['get']['parameters'][0];

        self::assertSame('path', $parameter['name']);
        self::assertSame(['dialect' => 'pcre2', 'fragment' => '.*'], $parameter['x-kinetis-route-constraint']);
        self::assertSame(['type' => 'string'], $parameter['schema']);
    }

    public function test_uses_the_route_configured_status_code_in_responses(): void
    {
        $spec = $this->generate();

        self::assertArrayHasKey('201', $spec['paths']['/users']['post']['responses']);
        self::assertArrayHasKey('200', $spec['paths']['/users']['get']['responses']);
    }

    public function test_describes_additional_response_attributes_alongside_the_route_default(): void
    {
        $spec = $this->generate();

        $responses = $spec['paths']['/users/{id}/maybe']['get']['responses'];

        self::assertArrayHasKey('200', $responses);
        self::assertArrayHasKey('404', $responses);
        self::assertSame('User not found.', $responses['404']['description']);
    }

    /**
     * The route's own status is described from the return type, schema
     * included. An attribute repeating that status is ignored rather
     * than replacing the entry with a description and no schema, which
     * would also leave the component it referenced defined and unused.
     */
    public function test_a_response_attribute_repeating_the_routes_own_status_is_ignored(): void
    {
        $router = new Router();
        $router->register(SameStatusResponseController::class);
        $spec = (new OpenApiGenerator($router))->generate();

        $responses = $spec['paths']['/echo']['get']['responses'];

        self::assertSame('Successful response', $responses['200']['description']);
        self::assertSame(
            ['$ref' => '#/components/schemas/UserResponse'],
            $responses['200']['content']['application/json']['schema'],
        );

        // The other statuses are additional, and still described.
        self::assertSame('Not found.', $responses['404']['description']);
        self::assertArrayNotHasKey('content', $responses['404']);
    }

    /**
     * The same rule for a route whose status is not the 200 default, so
     * the comparison is against the route's actual status rather than a
     * hardcoded one.
     */
    public function test_the_rule_holds_for_a_route_with_an_explicit_status(): void
    {
        $router = new Router();
        $router->register(SameStatusResponseController::class);
        $spec = (new OpenApiGenerator($router))->generate();

        $responses = $spec['paths']['/echo-created']['post']['responses'];

        self::assertSame('Successful response', $responses['201']['description']);
        self::assertArrayHasKey('content', $responses['201']);
        self::assertSame('Validation failed.', $responses['422']['description']);
    }

    /**
     * A declared body publishes that DTO's component schema under the
     * declared media type, through the same deduplication path a
     * request body and the default response use, so one DTO named by
     * two statuses is one component referenced twice, never two copies.
     * A status with no body keeps the description-only shape it had.
     */
    public function test_a_response_attribute_publishes_its_declared_body_under_its_media_type(): void
    {
        $router = new Router();
        $router->register(ResponseBodyController::class);
        $spec = (new OpenApiGenerator($router))->generate();

        $responses = $spec['paths']['/documented-errors']['get']['responses'];

        self::assertSame('User not found.', $responses['404']['description']);
        self::assertSame(
            ['application/json' => ['schema' => ['$ref' => '#/components/schemas/ApiError']]],
            $responses['404']['content'],
        );

        self::assertSame(
            ['application/problem+json' => ['schema' => ['$ref' => '#/components/schemas/ApiError']]],
            $responses['422']['content'],
        );

        self::assertSame('Temporarily unavailable.', $responses['503']['description']);
        self::assertArrayNotHasKey('content', $responses['503']);

        // One component for the DTO both statuses name, and it is the
        // real expanded schema rather than a placeholder.
        self::assertSame(
            ['title' => ['type' => 'string'], 'status' => ['type' => 'integer']],
            $spec['components']['schemas']['ApiError']['properties'],
        );
    }

    public function test_a_response_body_naming_no_class_fails_document_generation(): void
    {
        $router = new Router();
        $router->register(UndescribableResponseBodyController::class);

        $this->expectException(JsonSchemaException::class);
        $this->expectExceptionMessage('App\\NoSuchClass');

        (new OpenApiGenerator($router))->generate();
    }

    /**
     * A #[Query] or path parameter typed as a backed enum publishes the
     * enum's own domain (the JSON type its backing values carry and
     * the exact set of them), which is what Dispatcher binds it
     * against, so a client generating requests from this document can
     * send nothing the route rejects.
     */
    public function test_a_backed_enum_parameter_publishes_its_backing_type_and_case_values(): void
    {
        $router = new Router();
        $router->register(EnumParameterController::class);
        $spec = (new OpenApiGenerator($router))->generate();

        $parameters = $spec['paths']['/enum-query']['get']['parameters'];

        self::assertSame('query', $parameters[0]['in']);
        self::assertSame(['type' => 'string', 'enum' => ['asc', 'desc']], $parameters[0]['schema']);
        self::assertSame(['type' => 'integer', 'enum' => [1, 2, 3]], $parameters[1]['schema']);

        $pathParameter = $spec['paths']['/enum-path/{direction}']['get']['parameters'][0];
        self::assertSame('path', $pathParameter['in']);
        self::assertSame(['type' => 'string', 'enum' => ['asc', 'desc']], $pathParameter['schema']);
    }

    public function test_a_nullable_backed_enum_parameter_widens_both_its_type_and_its_case_set(): void
    {
        $router = new Router();
        $router->register(EnumParameterController::class);
        $spec = (new OpenApiGenerator($router))->generate();

        self::assertSame(
            ['type' => ['string', 'null'], 'enum' => ['asc', 'desc', null]],
            $spec['paths']['/enum-query-nullable']['get']['parameters'][0]['schema'],
        );
    }

    public function test_a_list_of_property_is_a_dollar_ref_array_not_an_inlined_bare_object(): void
    {
        $router = new Router();
        $router->register(OrderItemsController::class);
        $spec = (new OpenApiGenerator($router))->generate();

        $requestSchema = $spec['components']['schemas']['OrderWithItems'];
        self::assertSame(
            ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/OrderItem']],
            $requestSchema['properties']['items'],
        );

        $itemSchema = $spec['components']['schemas']['OrderItem'];
        self::assertSame('object', $itemSchema['type']);
        self::assertArrayHasKey('product', $itemSchema['properties']);
        self::assertSame(0, $itemSchema['properties']['quantity']['exclusiveMinimum']);
    }

    public function test_a_list_items_dto_reached_from_request_and_response_dedupes_to_one_entry(): void
    {
        $router = new Router();
        $router->register(OrderItemsController::class);
        $spec = (new OpenApiGenerator($router))->generate();

        // OrderWithItems is used as both the request body and (via the
        // fixture's echo-back return type) the response schema; OrderItem
        // reached through either one must resolve to the same component.
        $requestRef = $spec['components']['schemas']['OrderWithItems']['properties']['items']['items'];
        self::assertSame(['$ref' => '#/components/schemas/OrderItem'], $requestRef);
        self::assertCount(1, array_filter(array_keys($spec['components']['schemas']), static fn ($name) => $name === 'OrderItem'));
    }

    public function test_a_hidden_method_is_excluded_from_the_generated_document(): void
    {
        $spec = $this->generate();

        self::assertArrayNotHasKey('/users/dashboard', $spec['paths']);
    }

    public function test_a_hidden_controller_class_excludes_every_one_of_its_routes(): void
    {
        $router = new Router();
        $router->register(HiddenController::class);

        $spec = (new OpenApiGenerator($router))->generate();

        self::assertArrayNotHasKey('/internal/status', $spec['paths']);

        // The hidden route's own #[Body] DTO must never register a
        // components/schemas entry either; describeOperation() (the only
        // place that happens) never runs for a hidden route.
        self::assertArrayNotHasKey('components', $spec);
    }

    /**
     * The wrapper is reflected like any response class (every field
     * required, the object closed), and only `data` is replaced, inline,
     * so no shared wrapper component can merge two routes' item types.
     */
    public function test_a_paginated_item_attribute_describes_the_wrapper_inline_with_its_item_list(): void
    {
        $router = new Router();
        $router->register(PaginatedOrderController::class);
        $spec = (new OpenApiGenerator($router))->generate();

        $schema = $spec['paths']['/orders/paginated']['get']['responses']['200']['content']['application/json']['schema'];

        self::assertSame(
            [
                'type' => 'object',
                'properties' => [
                    'data' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/OrderResponse']],
                    'currentPage' => ['type' => 'integer'],
                    'perPage' => ['type' => 'integer'],
                    'total' => ['type' => 'integer'],
                    'lastPage' => ['type' => 'integer'],
                ],
                'required' => ['data', 'currentPage', 'perPage', 'total', 'lastPage'],
                'additionalProperties' => false,
            ],
            $schema,
        );
        self::assertArrayHasKey('OrderResponse', $spec['components']['schemas']);
    }

    public function test_a_paginated_item_attribute_keeps_a_cursor_wrappers_own_fields(): void
    {
        $router = new Router();
        $router->register(PaginatedOrderController::class);
        $spec = (new OpenApiGenerator($router))->generate();

        $schema = $spec['paths']['/orders/cursor']['get']['responses']['200']['content']['application/json']['schema'];

        self::assertSame(
            [
                'type' => 'object',
                'properties' => [
                    'data' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/OrderResponse']],
                    'nextCursor' => ['type' => ['string', 'null']],
                    'hasMore' => ['type' => 'boolean'],
                ],
                'required' => ['data', 'nextCursor', 'hasMore'],
                'additionalProperties' => false,
            ],
            $schema,
        );
        self::assertArrayNotHasKey('CursorPage', $spec['components']['schemas']);
    }

    /**
     * A wrapper with no constructor reflects as a closed object whose
     * `properties` is empty; the attribute is trusted and still adds `data`.
     */
    public function test_a_paginated_item_attribute_adds_data_to_a_wrapper_without_a_constructor(): void
    {
        $router = new Router();
        $router->register(PaginatedOrderController::class);
        $spec = (new OpenApiGenerator($router))->generate();

        $schema = $spec['paths']['/orders/constructorless']['get']['responses']['200']['content']['application/json']['schema'];

        self::assertSame(
            [
                'type' => 'object',
                'properties' => [
                    'data' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/OrderResponse']],
                ],
                'required' => [],
                'additionalProperties' => false,
            ],
            $schema,
        );
    }

    /**
     * Without the attribute a wrapper is an ordinary response class: a
     * component whose bare `array $data` is described as a JSON array,
     * the shape it carries on the wire.
     */
    public function test_a_wrapper_without_the_attribute_stays_an_ordinary_component(): void
    {
        $router = new Router();
        $router->register(PaginatedOrderController::class);
        $spec = (new OpenApiGenerator($router))->generate();

        $ref = $spec['paths']['/orders/paginated-bare']['get']['responses']['200']['content']['application/json']['schema'];

        self::assertSame(['$ref' => '#/components/schemas/OffsetPage'], $ref);
        self::assertSame(['type' => 'array'], $spec['components']['schemas']['OffsetPage']['properties']['data']);
    }

    /**
     * #[Hidden] is read from the class a route is registered on, not from
     * the class that declares its method. Router::register() no longer
     * accepts an inherited routed method at all, so this goes through
     * fromArray() (the path a compiled cache loads through) to reach the
     * distinction directly.
     */
    public function test_hidden_is_read_from_the_registered_class_not_the_declaring_one(): void
    {
        $router = Router::fromArray([[
            'httpMethod' => 'GET',
            'pathTemplate' => '/from-parent',
            'controllerClass' => HiddenChildOfRoutedBase::class,
            'controllerMethod' => 'fromParent',
            'status' => 200,
            'middleware' => [],
            'where' => [],
        ]]);

        $document = new OpenApiGenerator($router)->generate();

        // The declaring class carries no #[Hidden]; the registered one does.
        self::assertSame([], $document['paths']);
    }

    // KINETIS-75: the full generator pipeline (request-body dedup into
    // components/schemas included) must produce the identical nullable
    // representation JsonSchemaTest already proves at the unit level.

    public function test_a_nullable_body_field_is_widened_to_include_null_and_stays_required_without_a_default(): void
    {
        $router = new Router();
        $router->register(NullableFieldsController::class);
        $document = (new OpenApiGenerator($router))->generate();

        $ref = $document['paths']['/nullable-fields']['post']['requestBody']['content']['application/json']['schema'];
        self::assertSame(['$ref' => '#/components/schemas/NullableFieldsRequest'], $ref);

        $schema = $document['components']['schemas']['NullableFieldsRequest'];

        self::assertSame(['type' => ['string', 'null']], $schema['properties']['requiredNullable']);
        self::assertSame(['requiredNullable'], $schema['required'], 'only the defaultless field is required');
    }

    public function test_a_nullable_body_field_with_a_default_is_optional_and_widened(): void
    {
        $router = new Router();
        $router->register(NullableFieldsController::class);
        $document = (new OpenApiGenerator($router))->generate();

        $schema = $document['components']['schemas']['NullableFieldsRequest'];

        self::assertSame(['type' => ['string', 'null']], $schema['properties']['optionalNullable']);
        self::assertNotContains('optionalNullable', $schema['required']);
    }

    public function test_a_nullable_nested_dto_body_field_dedupes_to_an_any_of_wrapped_ref(): void
    {
        $router = new Router();
        $router->register(NullableFieldsController::class);
        $document = (new OpenApiGenerator($router))->generate();

        $schema = $document['components']['schemas']['NullableFieldsRequest'];

        self::assertSame(
            ['anyOf' => [['$ref' => '#/components/schemas/OrderItem'], ['type' => 'null']]],
            $schema['properties']['optionalItem'],
        );
        self::assertArrayHasKey('OrderItem', $document['components']['schemas']);
        self::assertNotContains('optionalItem', $schema['required']);
    }

    public function test_a_nullable_list_of_body_field_widens_the_arrays_own_type_and_keeps_a_ref_array(): void
    {
        $router = new Router();
        $router->register(NullableFieldsController::class);
        $document = (new OpenApiGenerator($router))->generate();

        $schema = $document['components']['schemas']['NullableFieldsRequest'];
        $itemsSchema = $schema['properties']['optionalItems'];

        self::assertSame(['array', 'null'], $itemsSchema['type']);
        self::assertSame(['$ref' => '#/components/schemas/OrderItem'], $itemsSchema['items']);
        self::assertNotContains('optionalItems', $schema['required']);
    }

    // The supported builtin set (see Hydrator::SUPPORTED_BUILTIN_TYPES),
    // proven end to end through a real registered HTTP route's own
    // generated OpenAPI document, not just via JsonSchema unit calls.

    public function test_a_body_dto_schema_covers_every_supported_builtin_category(): void
    {
        $router = new Router();
        $router->register(BuiltinCoverageController::class);
        $document = (new OpenApiGenerator($router))->generate();

        $ref = $document['paths']['/builtin-coverage']['post']['requestBody']['content']['application/json']['schema'];
        self::assertSame(['$ref' => '#/components/schemas/BuiltinCoverageRequest'], $ref);

        $schema = $document['components']['schemas']['BuiltinCoverageRequest'];

        self::assertSame(['type' => 'array'], $schema['properties']['tags']);
        self::assertSame(['type' => 'array'], $schema['properties']['items'], 'iterable gets the identical array schema as plain array');
        self::assertEquals((object) [], $schema['properties']['note'], 'mixed is the empty schema object, not the empty schema array');
        self::assertSame(['type' => 'boolean'], $schema['properties']['flag']);
        self::assertSame(['tags', 'items'], $schema['required']);
    }

    /**
     * The real, serialized wire shape, not just object-identity on the
     * in-memory schema array. A bare `[]` for `mixed`'s schema would
     * json_encode() as an invalid JSON *array* (`"note":[]`) where JSON
     * Schema requires an object; this pins the actual bytes so that
     * regression can never silently reappear.
     */
    public function test_the_serialized_openapi_document_encodes_mixed_as_a_json_object_not_an_array(): void
    {
        $router = new Router();
        $router->register(BuiltinCoverageController::class);
        $document = (new OpenApiGenerator($router))->generate();

        $encoded = json_encode($document, JSON_THROW_ON_ERROR);

        self::assertStringContainsString('"note":{}', $encoded);
        self::assertStringNotContainsString('"note":[]', $encoded);
    }

    /**
     * The requested end-to-end plain *nullable* array case, distinct
     * from #[ListOf]'s own nullable-array schema coverage
     * (test_a_nullable_list_of_body_field_widens_the_arrays_own_type_and_keeps_a_ref_array
     * above): a plain array's own schema has no `items` shape at all,
     * just the widened `type`.
     */
    public function test_a_nullable_plain_array_body_field_widens_its_type(): void
    {
        $router = new Router();
        $router->register(PlainArrayFieldController::class);
        $document = (new OpenApiGenerator($router))->generate();

        $schema = $document['components']['schemas']['PlainArrayFieldRequest'];

        self::assertSame(['type' => 'array'], $schema['properties']['tags']);
        self::assertSame(['type' => ['array', 'null']], $schema['properties']['optionalTags']);
        self::assertSame(['tags'], $schema['required']);
    }

    // Dispatcher::resolveBodyFromPlan() branches purely on the real
    // request's Content-Type header: any
    // #[Body] DTO genuinely accepts application/json,
    // application/x-www-form-urlencoded, and multipart/form-data alike,
    // unconditionally, so the generated document must advertise all
    // three, not just application/json.

    public function test_a_body_route_advertises_every_content_type_it_genuinely_accepts(): void
    {
        $router = new Router();
        $router->register(UserController::class);
        $document = (new OpenApiGenerator($router))->generate();

        $content = $document['paths']['/users']['post']['requestBody']['content'];

        self::assertSame(
            ['application/json', 'application/x-www-form-urlencoded', 'multipart/form-data'],
            array_keys($content),
        );

        // The identical schema (a $ref to the same component) under
        // every content type; Dispatcher hydrates the exact same DTO
        // class regardless of which of the three the client actually
        // sent, so there is nothing content-type-specific to differ.
        self::assertSame($content['application/json'], $content['application/x-www-form-urlencoded']);
        self::assertSame($content['application/json'], $content['multipart/form-data']);
    }

    /**
     * An UploadedFileInterface-typed #[Body] field has no constructor of
     * its own to expand into a schema (it's an interface, not a class
     * with fields): {type: string, format: binary} is the real,
     * correct OpenAPI convention for a file upload inside a
     * multipart-serialized schema instead, telling a client the field's
     * true shape rather than the generic {type: object} a bare
     * "expand the constructor" fallback would otherwise produce.
     */
    public function test_an_uploaded_file_typed_body_field_gets_the_real_binary_string_schema(): void
    {
        $router = new Router();
        $router->register(UploadController::class);
        $document = (new OpenApiGenerator($router))->generate();

        $schema = $document['components']['schemas']['AvatarUploadRequest'];

        self::assertSame(['type' => 'string', 'format' => 'binary'], $schema['properties']['avatar']);
        self::assertSame(['name', 'avatar'], $schema['required']);
    }

    public function test_an_upload_list_publishes_binary_string_items(): void
    {
        $document = (new OpenApiGenerator(self::uploadRouter()))->generate();

        self::assertSame(
            ['type' => 'array', 'items' => ['type' => 'string', 'format' => 'binary']],
            $document['components']['schemas']['PhotoUploadRequest']['properties']['photos'],
        );
    }

    /**
     * Only a multipart body can carry a file, and Dispatcher merges
     * uploaded files into a form-encoded body alone, so a JSON or
     * urlencoded entry beside this one would advertise a request that
     * cannot hydrate the DTO it names. The upload is found wherever the
     * compiled plan puts it: on the DTO itself, on a nested DTO, on a
     * list element, or on a DTO reached through a list element.
     *
     * @param class-string $controller
     */
    #[DataProvider('uploadBearingRoutes')]
    public function test_a_dto_declaring_an_upload_publishes_multipart_alone(string $controller, string $path): void
    {
        $router = new Router();
        $router->register($controller);
        $document = (new OpenApiGenerator($router))->generate();

        self::assertSame(
            ['multipart/form-data'],
            array_keys($document['paths'][$path]['post']['requestBody']['content']),
        );
    }

    /**
     * @return iterable<string, array{class-string, string}>
     */
    public static function uploadBearingRoutes(): iterable
    {
        yield 'a field of the DTO itself' => [UploadController::class, '/avatars'];
        yield 'a field of a nested DTO' => [UploadBindingController::class, '/profiles'];
        yield 'the element type of a list' => [UploadBindingController::class, '/photos'];
        yield 'a field of a list element DTO' => [UploadBindingController::class, '/galleries'];
    }

    /**
     * The narrowing is scoped to DTOs that actually declare an upload:
     * an upload-free DTO on the same generator keeps all three encodings
     * it genuinely accepts.
     */
    public function test_an_upload_free_dto_keeps_every_content_type_it_accepts(): void
    {
        $router = new Router();
        $router->register(UploadBindingController::class);
        $router->register(UserController::class);
        $document = (new OpenApiGenerator($router))->generate();

        self::assertSame(
            ['application/json', 'application/x-www-form-urlencoded', 'multipart/form-data'],
            array_keys($document['paths']['/users']['post']['requestBody']['content']),
        );
    }

    /**
     * An UploadedFileInterface-typed controller parameter is not
     * request-body input and is not synthesized into any: the route
     * publishes no requestBody at all. An application that needs its
     * upload input documented declares the file on a #[Body] DTO.
     */
    public function test_a_direct_upload_parameter_produces_no_generated_input_metadata(): void
    {
        $document = (new OpenApiGenerator(self::uploadRouter()))->generate();

        $operation = $document['paths']['/scans']['post'];

        self::assertArrayNotHasKey('requestBody', $operation);
        self::assertArrayNotHasKey('parameters', $operation);
    }

    /**
     * A rooted body publishes the document Dispatcher reads: a closed
     * object whose one required member holds the DTO's own component.
     * An unrooted route of the same DTO keeps its bare reference.
     */
    public function test_a_rooted_body_wraps_its_dto_reference_in_the_rooted_document(): void
    {
        $router = new Router();
        $router->register(UserController::class);
        $router->register(RootedBodyController::class);
        $document = (new OpenApiGenerator($router))->generate();

        $reference = ['$ref' => '#/components/schemas/CreateUserRequest'];
        $content = $document['paths']['/rooted/users']['post']['requestBody']['content'];

        self::assertSame(
            ['application/json', 'application/x-www-form-urlencoded', 'multipart/form-data'],
            array_keys($content),
        );

        foreach ($content as $mediaType) {
            self::assertSame(
                ['schema' => [
                    'type' => 'object',
                    'properties' => ['user' => $reference],
                    'required' => ['user'],
                    'additionalProperties' => false,
                ]],
                $mediaType,
            );
        }

        self::assertSame($reference, $document['paths']['/users']['post']['requestBody']['content']['application/json']['schema']);
    }

    public function test_a_rooted_upload_dto_still_publishes_multipart_alone(): void
    {
        $router = new Router();
        $router->register(RootedBodyController::class);
        $document = (new OpenApiGenerator($router))->generate();

        $content = $document['paths']['/rooted/avatars']['post']['requestBody']['content'];

        self::assertSame(['multipart/form-data'], array_keys($content));
        self::assertSame(
            ['profile' => ['$ref' => '#/components/schemas/AvatarUploadRequest']],
            $content['multipart/form-data']['schema']['properties'],
        );
    }

    private static function uploadRouter(): Router
    {
        $router = new Router();
        $router->register(UploadBindingController::class);

        return $router;
    }
}
