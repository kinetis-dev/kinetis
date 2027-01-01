# Changelog

Notable changes to `kinetis/orm`, newest first.

## 1.20.1

### Fixed

- `flush()` refuses an owned relationship holding an object of an unmapped subclass of its target with `InvalidEntityStateException`, as `persist()` refuses an unmapped class, before any SQL. It failed with a PHP `Error` instead.

## 1.20.0

### Added

- `OrmFactory::on($link)`, a factory over the same entities and JSON depth that runs on another link of the same dialect, such as a request's read-replica link: its managers and its `transaction()` use that link, and it tracks its own sessions. A transaction or a link of the other dialect is refused with `InvalidArgumentException`.
- `OrmFactoryRegistry::on($links)`, a registry whose factories for the given connections run on the given links, through `OrmFactory::on()`.

## 1.18.0

### Changed

- `OrmFactory::transaction()` throws `Kinetis\Persistence\Exception\TransactionAbortedException` unwrapped when a statement the callback ran on the session's PostgreSQL transaction failed and was caught: the transaction was rolled back, a known outcome, and `getPrevious()` is the first failed statement's `QueryException`. Every other COMMIT failure remains `CommitNotAcknowledgedException`. Requires `kinetis/persistence` 1.7.0.

## 1.17.1

### Fixed

- `#[Column(converter: ...)]` accepts a converter class declared with `@implements Converter<Email>` under PHPStan and Psalm. Its parameter was typed `class-string<Converter<object>>`, which an invariant template refused for any converter of a narrower class.

## 1.17.0

### Added

- `#[Transient]` leaves an entity property out of the mapping: it is never selected, hydrated, written or compared on flush, and no query can name it. It must declare a default value and carry no other attribute of this package; `MappingException` refuses either case when the metadata is built.
- The PHPStan extension leaves a `#[Transient]` property out of its always-read answer, so `property.onlyWritten` and `property.unusedType` apply to it.
- The README documents asymmetric visibility (`public private(set)`, `public protected(set)`) for an entity field outside code reads but cannot write.
- A readonly property maps a column of any mapped type, a converted one and an assigned identifier included: the constructor or hydration writes it once, so no flush writes it with a new value. A readonly class is an entity when it has an assigned identifier, no version and no relationship. `MappingException` refuses a readonly generated identifier, version or relationship, which the ORM writes after hydration.
- The PHPStan extension reports a mapped readonly property as initialized, so `property.uninitializedReadonly` does not report one hydration alone writes.
- `SessionTransaction::afterCommit()` registers a callback that `OrmFactory::transaction()` runs once the session committed, its flushed work was applied and its manager closed, so the callback sees generated keys and may open a session of its own. A session that does not commit drops the callbacks unrun; a callback failure makes `transaction()` throw `Kinetis\Persistence\Exception\AfterCommitException` after every callback ran.
- `SessionTransaction` implements `Kinetis\Persistence\Contract\ReportsDatabaseIdentity` with its transaction's identity, and throws `TransactionException` when that transaction reports none.
- `#[Embedded]` maps an entity property typed with a final `#[Embeddable]` class, nullable or not, to one column of the entity's table per property of that class, named by a prefix (`price_` for `$price` unless `#[Embedded(prefix: ...)]` names it) and the property's column name. A property of an embeddable may itself be `#[Embedded]` at any depth, its prefix and path chained (`address_geo_lat` under `address.geo.lat`); a class enclosing itself is refused. Each column loads, snapshots and writes on its own, so an equal replacement writes nothing; a nullable one, at any depth, is null exactly when every column under it is NULL, and a non-nullable one holds an object whenever its enclosing one does. Predicates, orders and cursors name a field path such as `price.amount`; `where()` and `whereIn()` also compare an embedded property as a whole with `=`, column by column, while an order or cursor on it is refused. Identifiers, versions, relationships, converters on the whole value and collections are refused when the metadata is built, at every depth.
- The PHPStan extension treats every non-static property of an `#[Embeddable]` class as read, and a readonly one as initialized.
- `#[Column(converter: ...)]` maps a property typed with a class the ORM does not map itself through a final `Kinetis\Orm\Converter`: `fromDatabase()` builds the value object on load, `toDatabase()` writes and snapshots its column value, and predicates, `find()` and cursors take an instance or the column value. An assigned identifier may be such a value object; the identity map, foreign keys and join rows hold its column value.

### Changed

- `SessionTransaction` is `final` rather than `final readonly`, since it owns the session's after-commit list.
- Every property in `MetadataRegistry::toArray()` carries a `converter` key and an `embedded` key, a converted property has the type `converted`, and every entity carries an `embeddeds` list. Metadata exported by an earlier release is refused as stale by `fromArray()`; rebuild it.
- `EntityRepository::find()` and `findOrFail()` take `int|string|object`, and `EntityQuery::cursorPaginate()` takes `string|object|null` as its cursor.
- `MappingException::invalidValue()` takes the failure that caused it as an optional previous exception.

## 1.16.0

### Added

- `OrmFactory::jsonDepth()` and `EntityManager::jsonDepth()` return the connection's JSON depth: the most levels of nested arrays and objects a JSON property holds, as the server stores them.

### Fixed

- A JSON property's value nested deeper than the server stores is refused with `MappingException` from `persist()` or `flush()`, naming the entity class, the property and the limit, before any SQL. It no longer reaches the server and fails there with a driver error.

### Changed

- The JSON depth is the connection's server's instead of 511 levels everywhere: 100 on MySQL, 31 on MariaDB before 12.2, and 2499 on MariaDB 12.2 and later and on PostgreSQL. `OrmFactory::create()` reads it once from the link through `Kinetis\Persistence\Contract\ReportsJsonDepth`, refuses a link that does not implement it with `InvalidArgumentException`, and on a MySQL-family link opens a connection when none is open yet. Loading decodes at that depth, so a stored document nested deeper throws `MappingException` on load.
- A link class defined outside `kinetis/persistence` must now implement `ReportsJsonDepth` before `OrmFactory::create()` accepts it.

## 1.15.0

### Added

- A property declared `stdClass` or `?stdClass` maps a JSON column that holds a JSON object, recorded in the metadata with the type `jsonObject`. A property declared `array|stdClass` or `array|stdClass|null` maps a JSON column that holds a JSON object or array, recorded with the type `jsonObjectOrList`.
- Such a property loads its column with every JSON object a `stdClass` and every JSON array a list at any depth, so `{}` and `[]` stay distinct through a load, an untouched flush and a write. It admits exact `stdClass` instances and lists of the JSON leaves, nested at most 511 levels deep; a `stdClass` subclass, any other object, an array with keys other than `0` to `n-1`, and a property name starting with a NUL byte are refused before SQL.

### Changed

- The `MetadataRegistry` type vocabulary gains `jsonObject` and `jsonObjectOrList`. An `array` or `?array` property keeps the type `json` and its existing loading, admitted values and messages.
