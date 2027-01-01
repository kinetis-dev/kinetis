# Changelog

Notable changes to `kinetis/framework`, newest first.

## 1.45.0

### Added

- `Kinetis\Http\RequestMethod`, the request's HTTP method, which `Kernel` binds into every request's `RequestScope` before routing. `isSafe()` is true for `GET`, `HEAD`, `OPTIONS` and `QUERY`. A job's, a command's or an MCP message's scope holds none.

## 1.44.0

### Added

- `Kinetis\Http\Attributes\Head`, a route attribute for an explicit `HEAD` route.
- `Kinetis\Http\Attributes\QueryMethod`, a route attribute for HTTP `QUERY` (RFC 10008). `#[Body]` binds its body; `#[Query]` still binds a query-string value.
- `Kinetis\Http\Middleware\ConditionalRequestMiddleware`, opt-in. For a `GET`, `HEAD` or `QUERY` request and a buffered `200`, it adds a weak `ETag` hashed from the body when the handler set no `ETag` or `Last-Modified`, and answers `304` to a matching `If-None-Match` or, without one, to an `If-Modified-Since` at or after `Last-Modified`. The `304` drops the body, `Content-Type` and `Content-Length` and keeps every other header.
- `RuntimeAdapterConformanceTestCase` holds an adapter to a `HEAD` response's declared `Content-Length` and empty body, and to a `HEAD` stream sent without a body or refused as `GET` is.

### Changed

- A `HEAD` request that no `HEAD` route matches runs the `GET` route for its path, and a `405` that allows `GET` allows `HEAD` too.
- `Kernel` answers every `HEAD` request without a body, after the global middleware: a buffered response declares the `Content-Length` of the body it drops unless it carries one, and a streamed response is abandoned before its emitter runs.
- `CorsMiddleware` allows `QUERY` by default.
- The generated OpenAPI document is version `3.2.0`. A `QUERY` route is a `query` operation; a `GET` route answering `HEAD` adds no `head` operation. Swagger UI renders 3.2 from 5.32.0.

## 1.42.0

### Added

- `Kinetis\Http\Middleware\CrossOriginProtectionMiddleware`, opt-in protection against cross-origin request forgery without a token. A non-`GET`/`HEAD`/`OPTIONS` request whose `Sec-Fetch-Site` is not `same-origin` or `none`, or, without `Sec-Fetch-Site`, whose `Origin` authority differs from the request's, answers `403` unless its `Origin` is one of the constructor's trusted origins.

## 1.37.0

### Added

- `Kinetis\Http\StringStream`, a string-backed PSR-7 stream with no resource behind it.
- `AppScope::bind()` takes `eager: true`: `boot()` builds that shared binding once the bindings are locked and before it returns, and a failure building it fails `boot()`. A later `bind()` or `instance()` under the same id replaces the eager mark with the binding; `eager: true` with `shared: false` throws `LogicException`.
- `Config::scopes(string $key)` lists every connection name whose `Config::scopedKey()` form of `$key` is set, `default` first.

### Changed

- `RuntimeAdapterInterface` changed, and a third-party runtime adapter must be updated to it: `clientConnection()` is removed, `isPersistent()` is renamed `collectsCyclesAfterRequest()`, and the handler `run()` calls takes the request's `ClientConnectionInterface` as its second argument. The two entries below give the detail.
- `RuntimeAdapterInterface::run()` calls its handler with the request and that request's `ClientConnectionInterface`; `clientConnection()` is removed. `Kernel::handle()` takes the connection as an optional second argument and binds `UnobservableClientConnection` without one, and the `Kernel` constructor no longer takes `clientConnection`.
- `RuntimeAdapterInterface::isPersistent()` is renamed `collectsCyclesAfterRequest()`, and the `Kernel` constructor's `isPersistent` argument `collectsCyclesAfterRequest`.
- A streamed response's emitter writes its body through a `Kinetis\Runtime\ResponseWriter` the runtime passes it: `StreamableResponseInterface::getEmitter()` returns a `Closure(ResponseWriter): void`, and an emitter that writes with `echo` and `flush()` must be updated to `$writer->write()`. A write to a client that has left throws `Kinetis\Runtime\Exception\ClientGoneException`, which `SuperglobalsBridge` logs at `info`. `EventStream` writes each event and heartbeat through the writer and ends at the write that finds the client gone, instead of checking `isGone()` after it.
- The `501` message for a `StreamableResponseInterface` a runtime cannot stream is `RuntimeAdapterInterface::STREAMING_NOT_SUPPORTED_MESSAGE`.
- `Kernel` keeps no request state between calls. A streamed response that is neither emitted nor abandoned releases its request scope from a callback its lease queues on the event loop when the last reference goes, with a warning, instead of at the start of the next request or before `handle()` answers.
- `NoProcessGlobalsRule` and `NoStaticPropertiesRule` name the cause they report, state a persistent or concurrent runtime shares across the requests one process serves, rather than particular runtimes.
- Plain-text and JSON responses are built on a `StringStream` in one construction, and an empty request body is staged without a temporary stream.
- `SecurityHeadersMiddleware` returns the response unchanged when it already carries every configured header.

### Removed

- `StreamedResponse::carries()`, which had no caller outside `Kernel`.

### Fixed

- A request handled while an earlier request's streamed response was still waiting to be emitted no longer releases that response's request scope.
- `FpmAdapter` gives the event loop one turn after the response, so work a request left queued runs before the script ends.
- `AppScope` and `RequestScope` resolution is safe when several Fibers resolve at once, the tasks one request runs with `concurrently()` included. A Fiber no longer gets a `CircularDependencyException` for an id another Fiber is resolving; one asking for a shared binding under construction waits for it and receives the same instance or the same exception, so `RequestScope` builds a shared id once per request. A cycle across Fibers, and an id resolved from a Fiber its own factory started, raise `CircularDependencyException` instead of waiting forever.

## 1.36.0

### Added

- `DiscoveryContext::packageDirectories(string $key)` returns the directory each installed package declares under `extra.kinetis.{$key}`, by package name and sorted by it, for a discovery section that compiles files packages ship. A declaration that is not a relative path to an existing directory inside the package fails the compile with `Kinetis\Cache\Exception\InvalidPackageDirectoryException`.

## 1.35.0

### Changed

- `#[MultipleOf]` reports a value that is not an `int` with the code `integer_expected` instead of `not_an_integer`, which stays the Hydrator's code for an integer outside the platform range or spelled as a non-integer. Each code now has one sentence.
- `#[MinLength]`, `#[MaxLength]`, `#[MinItems]`, `#[MaxItems]` and `#[FileSize]` name their unit in the singular for a bound of 1: `must be at least 1 character.`, `must contain at most 1 item.`, `must be at least 1 byte.`.

## 1.33.0

### Added

- `Kinetis\Http\EventStream::response()` answers with a Server-Sent Events stream of `Kinetis\Http\ServerEvent` values: one flushed frame per event, a `: ping` heartbeat while the source waits on the event loop, and an end when the client is gone or an optional `maxDuration` has elapsed.

## 1.32.0

### Added

- `#[ObjectMap(keepObjects: true)]` keeps the JSON shape inside an object map: the parameter is still an array keyed by the object's member names, and every nested JSON object becomes a `stdClass` and every JSON array a list at any depth, so `json_encode()` writes `{}` and `[]` back as they arrived. The parameter's constraints read the same value. Without the option, nested objects stay plain arrays, and the JSON Schema is unchanged either way.

### Changed

- `Hydrator::objectMap()` returns the parameter's `ObjectMap` attribute, or `null` without one, instead of a `bool`.
- `Hydrator::resolveObjectMap()` takes `bool $keepObjects` before `$constraints`.
- A `HydrationPlanParameter` carries `keepObjects`. A compiled artifact from an earlier version fails validation and is recompiled.

## 1.31.0

### Added

- `#[FileMediaType(array $types)]` validates an uploaded file against exact `type/subtype` media types detected from its content by libmagic. A mismatch reports `file_media_type` with the declared `choices` and the detected `media_type`. The client's media type and filename are not consulted, and the stream is left rewound.

### Changed

- `kinetis/framework` requires `ext-fileinfo`.

## 1.30.0

### Added

- `kinetis <command> --help` and `kinetis <command> -h` print the command's usage and description to STDOUT and exit `0` without building configuration, running the bootstrap chain, or calling the command.
- `kinetis --help`, `kinetis -h` and `kinetis help` print the usage line and the command list to STDOUT and exit `0`. `help` applies only while no discovered command is named `help`.
- `TestApplication::command()` returns the command's help for the same flags instead of running it.

### Changed

- A command no longer receives a `--help` or `-h` argument; the console consumes it.
