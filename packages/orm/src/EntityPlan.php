<?php

declare(strict_types=1);

namespace Kinetis\Orm;

use BackedEnum;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use JsonException;
use Kinetis\Orm\Exception\InvalidEntityStateException;
use Kinetis\Orm\Exception\MappingException;
use Kinetis\Orm\Flush\Reference;
use Kinetis\Orm\Metadata\MetadataRegistry;
use Kinetis\Orm\Attributes\Id;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionProperty;
use stdClass;
use Throwable;

/**
 * @internal One entity's runtime mapping, built once by OrmFactory from its
 *           MetadataRegistry entry. It keeps the reflection that allocates,
 *           reads and writes the entity, never an entity or request state.
 *
 * Values follow the driver-value domain of Kinetis\QueryBuilder\RowMapper:
 * a string is a string; an int is an int or its canonical decimal string; a
 * float is a finite int, float or numeric string; a bool is a bool, 0, 1,
 * "0" or "1"; a backed enum is a case or a backing value under its backing
 * type's rule; a timestamp is a DateTimeImmutable in any zone or a UTC
 * "Y-m-d H:i:s" string with up to six fraction digits, in UTC years 0001 to
 * 9999, and a string loads as a DateTimeImmutable in UTC; a date is a Date
 * or its exact "Y-m-d" string, and a string loads as a Date; a json value
 * is an array whose leaves are null, bool, int, finite float or UTF-8
 * string, nested at most the connection's JSON depth in arrays, or the
 * JSON text of one, and a string loads decoded into arrays; a jsonObject
 * value is a stdClass, and a jsonObjectOrList value a stdClass or a list,
 * whose members are those leaves, lists and exact stdClass instances
 * within the same depth, or the JSON text of one, and a string loads
 * decoded with every JSON object a stdClass; null only where the property
 * type allows it.
 *
 * A database value is a converted value with a backed enum replaced by its
 * backing value, a DateTimeImmutable by its UTC "Y-m-d H:i:s.u" string, a
 * Date by its "Y-m-d" string and a json array or stdClass by its JSON
 * encoding. Predicate parameters, cursors, snapshots and written rows all
 * use it, so a loaded value and the same value read back from the entity
 * compare identical, one instant has one database value in every zone, and
 * a json value compares by the JSON text its loaded value encodes to, so
 * text the server stores respaced or reordered is no change.
 *
 * A converted property's value is an instance of its declared class, and a
 * driver value becomes one through its converter's fromDatabase(); its
 * database value is what the converter's toDatabase() returns. null never
 * reaches the converter.
 *
 * A #[BelongsTo] property is one of the mapped properties, over its
 * foreign-key column. Its converted and database value is the target's
 * identifier as the database stores it, a converted identifier included,
 * and instantiate() leaves the property uninitialized.
 *
 * An #[Embedded] property maps no column of its own: each property of its
 * #[Embeddable] class is one of the mapped properties, named
 * "{embedded}.{property}" and read and written on the embeddable object
 * the entity holds. instantiate() builds that object without its
 * constructor, as it builds the entity, so every load holds a new one.
 * An #[Embeddable] class may hold another through its own #[Embedded]
 * property, whose mapped properties are named by the whole path, such as
 * "address.geo.lat".
 *
 * A nullable #[Embedded] property, at any depth, is null exactly when every
 * column under it, nested ones included, is NULL: such a row loads it as
 * null, null writes NULL to each, and an embeddable whose properties are
 * all null, recursively, is refused for it, since it would load back as
 * null. A non-nullable one holds an object whenever the property enclosing
 * it does, even when all its columns are NULL, and each non-nullable
 * property inside that object must then have a value.
 *
 * An inverse relationship and a #[ManyToMany] join collection map no
 * column, so they are kept apart from the mapped properties: conversion,
 * instantiate(), extract() and every column operation leave them out, and
 * only the relationship methods reach them.
 *
 * @template T of object
 * @phpstan-import-type EmbeddedMapping from MetadataRegistry
 * @phpstan-import-type EntityMapping from MetadataRegistry
 * @phpstan-import-type InverseMapping from MetadataRegistry
 * @phpstan-import-type JoinMapping from MetadataRegistry
 * @phpstan-import-type PropertyMapping from MetadataRegistry
 * @psalm-import-type EmbeddedMapping from MetadataRegistry
 * @psalm-import-type EntityMapping from MetadataRegistry
 * @psalm-import-type InverseMapping from MetadataRegistry
 * @psalm-import-type JoinMapping from MetadataRegistry
 * @psalm-import-type PropertyMapping from MetadataRegistry
 */
final class EntityPlan
{
    /**
     * A timestamp's UTC string: the pattern fixes the shape and the parse
     * checks the calendar. PHP parses year 0000 without a warning, so the
     * pattern refuses it.
     */
    private const string TIMESTAMP = '/^(?!0000)\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(?:\.\d{1,6})?$/D';

    private const int JSON_ENCODE = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION;

    private const array JSON_TYPES = ['json', 'jsonObject', 'jsonObjectOrList'];

    /** @var class-string<T> */
    public readonly string $class;

    public readonly string $table;

    /** The identifier property's name. */
    public readonly string $id;

    /** Whether the database generates the identifier when the entity is inserted. */
    public readonly bool $generated;

    /** The version property's name, or null when the entity is not versioned. */
    public readonly ?string $version;

    /** @var ReflectionClass<T> */
    private readonly ReflectionClass $reflection;

    /** @var array<string, PropertyMapping> */
    private readonly array $properties;

    /**
     * Each mapped property's reflection: on the entity, or for a property of
     * an embeddable on its #[Embeddable] class.
     *
     * @var array<string, ReflectionProperty>
     */
    private readonly array $accessors;

    /** @var array<string, EmbeddedMapping> by path, each enclosing one before those it encloses */
    private readonly array $embeddeds;

    /** @var array<string, string|null> each #[Embedded] path's enclosing #[Embedded] path, or null on the entity */
    private readonly array $parents;

    /** @var array<string, list<string>> each #[Embedded] path's mapped properties, nested ones included */
    private readonly array $leaves;

    /** @var array<string, bool> whether an #[Embedded] path or one enclosing it is nullable, so its columns can be NULL */
    private readonly array $optional;

    /** @var array<string, ReflectionProperty> each #[Embedded] property, on the entity or its enclosing #[Embeddable] class */
    private readonly array $embeddedAccessors;

    /** @var array<string, ReflectionClass<object>> each #[Embedded] path's class */
    private readonly array $embeddables;

    /** @var array<string, InverseMapping> */
    private readonly array $inverses;

    /** @var array<string, ReflectionProperty> */
    private readonly array $inverseAccessors;

    /** @var array<string, JoinMapping> */
    private readonly array $joins;

    /**
     * One instance per converted property, built when the plan is.
     *
     * @var array<string, Converter<object>>
     */
    private readonly array $converters;

    /**
     * The class each converted property holds: its declared class, or for a
     * #[BelongsTo] its target identifier's.
     *
     * @var array<string, class-string>
     */
    private readonly array $valueClasses;

    /** @var array<string, ReflectionProperty> */
    private readonly array $joinAccessors;

    /**
     * @param EntityMapping $mapping
     * @param positive-int $jsonDepth the levels of arrays and objects a json value of the connection nests at most
     */
    public function __construct(array $mapping, private readonly int $jsonDepth)
    {
        /** @var class-string<T> $class */
        $class = $mapping['class'];
        $this->class = $class;
        $this->table = $mapping['table'];
        $this->id = $mapping['id'];
        $this->generated = $mapping['generated'];
        $this->version = $mapping['version'];
        $this->reflection = new ReflectionClass($class);

        $embeddeds = [];
        $parents = [];
        $leaves = [];
        $optional = [];
        $embeddedAccessors = [];
        /** @var array<string, ReflectionClass<object>> $embeddables filled below, each enclosing path first */
        $embeddables = [];

        foreach ($mapping['embeddeds'] as $embedded) {
            $path = $embedded['name'];
            $dot = strrpos($path, '.');
            $parent = $dot === false ? null : substr($path, 0, $dot);
            $embeddeds[$path] = $embedded;
            $parents[$path] = $parent;
            $leaves[$path] = [];
            // @phpstan-ignore offsetAccess.notFound (the registry lists each enclosing path before those it encloses)
            $optional[$path] = $embedded['nullable'] || ($parent !== null && $optional[$parent]);
            // @phpstan-ignore offsetAccess.notFound (the registry lists each enclosing path before those it encloses)
            $holder = $parent === null ? $this->reflection : $embeddables[$parent];
            $embeddedAccessors[$path] = $holder->getProperty($dot === false ? $path : substr($path, $dot + 1));
            $embeddables[$path] = new ReflectionClass($embedded['class']);
        }

        $properties = [];
        $accessors = [];

        foreach ($mapping['properties'] as $property) {
            $name = $property['name'];
            $properties[$name] = $property;

            // @phpstan-ignore offsetAccess.notFound (a property's embedded path, and each enclosing it, is one of the mapped embeddeds)
            for ($path = $property['embedded']; $path !== null; $path = $parents[$path]) {
                $leaves[$path][] = $name;
            }

            // A leaf is named "{embedded}.{property}".
            $accessors[$name] = $property['embedded'] === null
                ? $this->reflection->getProperty($name)
                // @phpstan-ignore offsetAccess.notFound (a property's embedded path is one of the mapped embeddeds)
                : $embeddables[$property['embedded']]->getProperty(substr($name, strlen($property['embedded']) + 1));
        }

        $this->properties = $properties;
        $this->accessors = $accessors;
        $this->embeddeds = $embeddeds;
        $this->parents = $parents;
        $this->leaves = $leaves;
        $this->optional = $optional;
        $this->embeddedAccessors = $embeddedAccessors;
        $this->embeddables = $embeddables;

        [$this->converters, $this->valueClasses] = self::converters($properties, $accessors);
        [$this->inverses, $this->inverseAccessors] = $this->relationships($mapping['inverses']);
        [$this->joins, $this->joinAccessors] = $this->relationships($mapping['joins']);
    }

    /**
     * A converter instance and the value class it converts for every
     * property that names a converter.
     *
     * @param array<string, PropertyMapping> $properties
     * @param array<string, ReflectionProperty> $accessors
     * @return array{array<string, Converter<object>>, array<string, class-string>}
     */
    private static function converters(array $properties, array $accessors): array
    {
        $converters = [];
        $valueClasses = [];

        foreach ($properties as $name => $property) {
            if ($property['converter'] === null) {
                continue;
            }

            $converters[$name] = new $property['converter']();
            $valueClasses[$name] = self::className(
                // @phpstan-ignore offsetAccess.notFound ($accessors holds every one of $properties)
                $property['target'] === null ? $accessors[$name] : self::identifierOf($property['target']),
            );
        }

        return [$converters, $valueClasses];
    }

    /**
     * Inverse or join relationships by name, and the property each one is
     * held in.
     *
     * @template R of array{name: string, ...}
     * @param list<R> $relationships
     * @return array{array<string, R>, array<string, ReflectionProperty>}
     */
    private function relationships(array $relationships): array
    {
        $byName = [];
        $accessors = [];

        foreach ($relationships as $relationship) {
            $byName[$relationship['name']] = $relationship;
            $accessors[$relationship['name']] = $this->reflection->getProperty($relationship['name']);
        }

        return [$byName, $accessors];
    }

    /**
     * @return list<string> every mapped column, in declaration order
     */
    public function columns(): array
    {
        return array_column($this->properties, 'column');
    }

    /**
     * The column a predicate, order or cursor on $property names.
     *
     * @throws MappingException for a property this entity does not map, one that maps no column or several, or a json property
     */
    public function column(string $property): string
    {
        $mapping = $this->property($property);

        return in_array($mapping['type'], self::JSON_TYPES, true)
            ? throw MappingException::jsonColumn($this->class, $property)
            : $mapping['column'];
    }

    /**
     * @return class-string the entity the relationship $property references, or the entity an inverse or join relationship holds
     * @throws MappingException for a property this entity does not map, or one that is not a relationship
     */
    public function target(string $property): string
    {
        return $this->inverses[$property]['target']
            ?? $this->joins[$property]['target']
            ?? $this->property($property)['target']
            ?? throw MappingException::notARelation($this->class, $property);
    }

    /**
     * @return InverseMapping|null the inverse relationship named $property, or null for any other name
     */
    public function inverse(string $property): ?array
    {
        return $this->inverses[$property] ?? null;
    }

    /**
     * @return JoinMapping|null the #[ManyToMany] relationship named $property, or null for any other name
     */
    public function join(string $property): ?array
    {
        return $this->joins[$property] ?? null;
    }

    /**
     * Every owning #[ManyToMany] relationship, in declaration order: the
     * join collections flush() diffs and writes. An inverse one is left out,
     * because the owning side writes every row of its table.
     *
     * @return array<string, JoinMapping>
     */
    public function owningJoins(): array
    {
        return array_filter($this->joins, static fn (array $join): bool => $join['mappedBy'] === null);
    }

    /**
     * Every #[BelongsTo] property, in declaration order: the entity class it
     * references, and whether its foreign-key column admits null, which is
     * what a reference loop can be broken through.
     *
     * @return array<string, array{class-string, bool}>
     */
    public function relations(): array
    {
        $relations = [];

        foreach ($this->properties as $name => $property) {
            $target = $property['target'];

            if ($target !== null) {
                $relations[$name] = [$target, $property['nullable']];
            }
        }

        return $relations;
    }

    /**
     * Every owned inverse relationship, in declaration order: the aggregate
     * ownership edges flush() discovers, removes and reconciles along.
     *
     * @return array<string, InverseMapping>
     */
    public function owned(): array
    {
        return array_filter($this->inverses, static fn (array $inverse): bool => $inverse['owned']);
    }

    /**
     * A predicate value for $property, admitted and converted like a loaded
     * value, as a database value. A relationship admits its target's
     * identifier, not an entity. A converted property, or a relationship to
     * an entity with a converted identifier, admits an instance of its class,
     * bound as toDatabase() writes it, or a database value, bound unchanged.
     * A field of a nullable embeddable, or of one a nullable embeddable
     * encloses, admits null, which its column holds while that embeddable
     * is null.
     *
     * @throws MappingException
     */
    public function parameter(string $property, mixed $value): null|bool|int|float|string
    {
        $mapping = $this->property($property);

        // @phpstan-ignore offsetAccess.notFound ($optional holds every embedded path)
        if ($value === null && $mapping['embedded'] !== null && $this->optional[$mapping['embedded']]) {
            return null;
        }

        if ($mapping['converter'] === null || $value === null) {
            return $this->databaseValue($mapping, $this->convert($mapping, $value));
        }

        // @phpstan-ignore offsetAccess.notFound (a converted property has a value class and a converter)
        $class = $this->valueClasses[$property];

        return match (true) {
            // @phpstan-ignore offsetAccess.notFound (a converted property has a value class and a converter)
            $value instanceof $class => $this->converters[$property]->toDatabase($value),
            is_int($value), is_float($value), is_string($value), is_bool($value) => $value,
            default => throw MappingException::invalidValue(
                $this->class,
                $property,
                $this->table,
                $mapping['column'],
                $this->expected($mapping),
                $value,
            ),
        };
    }

    /** Whether $property names an #[Embedded] property, at any depth, such as "price" or "address.geo". */
    public function isEmbedded(string $property): bool
    {
        return isset($this->embeddeds[$property]);
    }

    /**
     * The column and database value of every mapped property under the
     * #[Embedded] path $path, read from the predicate value $value as a flush
     * reads it: an instance of its #[Embeddable] class, or null where the
     * columns under it can all be NULL, for a nullable path or one a
     * nullable path encloses, as a field of either admits null.
     *
     * @return array<string, null|bool|int|float|string> column => database value, in declaration order
     * @throws MappingException for a value of another class, null for a path no nullable path encloses, an object a nullable path
     *         could not hold because its properties are all null, or a property value its property does not admit
     * @throws InvalidEntityStateException for an uninitialized property of the value
     */
    public function embeddedParameters(string $path, mixed $value): array
    {
        $class = ($this->embeddeds[$path] ?? throw MappingException::unknownProperty($this->class, $path))['class'];
        // @phpstan-ignore offsetAccess.notFound ($optional holds every embedded path)
        $optional = $this->optional[$path];
        $values = [];

        if ($value !== null || !$optional) {
            if (!$value instanceof $class) {
                throw MappingException::embeddedPredicate(
                    $this->class,
                    $path,
                    "it takes a {$class}" . ($optional ? ', or null' : '') . ', got ' . get_debug_type($value),
                );
            }

            $held = $this->held($value, $path);

            // @phpstan-ignore offsetAccess.notFound ($leaves holds every embedded path)
            foreach ($this->leaves[$path] as $leaf) {
                $values[$leaf] = $this->leafValue($held, $leaf);
            }

            $empty = $this->empty($held, $values);

            if ($empty !== null) {
                throw MappingException::embeddedPredicate(
                    $this->class,
                    $empty,
                    'it holds an embeddable whose properties are all null, which no row stores for a nullable property; compare null instead',
                );
            }
        }

        $parameters = [];

        // @phpstan-ignore offsetAccess.notFound ($leaves holds every embedded path)
        foreach ($this->leaves[$path] as $leaf) {
            // @phpstan-ignore offsetAccess.notFound (a leaf is a mapped property)
            $parameters[$this->properties[$leaf]['column']] = $values[$leaf] ?? null;
        }

        return $parameters;
    }

    /**
     * A page cursor for $property. A timestamp or date cursor is admitted
     * like a predicate value and becomes its database value, so a malformed
     * one never reaches SQL and a timestamp offset never reaches a server
     * that would shift it through its session time zone. A converted
     * property's cursor is its database value as a string, or an instance of
     * its class, bound as toDatabase() writes it. Any other cursor, and null,
     * pass as given.
     *
     * @throws MappingException
     */
    public function cursor(string $property, string|object|null $cursor): ?string
    {
        if (is_object($cursor)) {
            $mapping = $this->property($property);

            return $mapping['converter'] !== null
                ? (string) $this->parameter($property, $cursor)
                : throw MappingException::invalidValue(
                    $this->class,
                    $property,
                    $this->table,
                    $mapping['column'],
                    'a string cursor',
                    $cursor,
                );
        }

        if ($cursor === null || !in_array($this->property($property)['type'], ['timestamp', 'date'], true)) {
            return $cursor;
        }

        /** @var string a non-null timestamp's or date's database value */
        return $this->parameter($property, $cursor);
    }

    /**
     * A caller's identifier, converted to the key the identity map holds: the
     * identifier's database value.
     *
     * @throws MappingException
     */
    public function identifier(int|string|object $id): int|string
    {
        // @phpstan-ignore offsetAccess.notFound (the identifier is a mapped property)
        $property = $this->properties[$this->id];

        return $this->key($property, $this->convert($property, $id));
    }

    /**
     * Every mapped column of $row, converted before anything is allocated:
     * the identifier first, then each property. Extra columns are ignored.
     * The columns of an embeddable that loads as null convert to null
     * without each property's own nullability being asked.
     *
     * @param array<string, mixed> $row
     * @return array{int|string, array<string, mixed>} the identifier and the value of every property
     * @throws MappingException
     */
    public function convertRow(array $row): array
    {
        // @phpstan-ignore offsetAccess.notFound (the identifier is a mapped property)
        $identifier = $this->properties[$this->id];
        $id = $this->convert($identifier, $this->read($row, $identifier));

        if ($id === null) {
            throw MappingException::nullIdentifier($this->class);
        }

        // @phpstan-ignore offsetAccess.notFound (a leaf is a mapped property)
        $absent = $this->absent(fn (string $leaf): bool => $this->read($row, $this->properties[$leaf]) === null);

        $values = [];

        foreach ($this->properties as $name => $property) {
            $values[$name] = match (true) {
                $name === $this->id => $id,
                // @phpstan-ignore offsetAccess.notFound (absent() answers every embedded path)
                $property['embedded'] !== null && $absent[$property['embedded']] => null,
                default => $this->convert($property, $this->read($row, $property)),
            };
        }

        return [$this->key($identifier, $id), $values];
    }

    /**
     * Allocates the entity without its constructor and writes every
     * column-mapped property directly but a relationship, which stays
     * uninitialized until it is eagerly loaded, as every inverse
     * relationship does. Each embeddable is allocated the same way, its
     * properties written, and then assigned to its #[Embedded] property on
     * the entity or on the embeddable enclosing it. No hook, setter or magic method runs: hooked properties are refused when
     * the metadata is built.
     *
     * @param array<string, mixed> $values convertRow()'s values
     * @return T
     */
    public function instantiate(array $values): object
    {
        $entity = $this->reflection->newInstanceWithoutConstructor();
        $held = [];

        // @phpstan-ignore offsetAccess.notFound (convertRow() gives a value for every leaf)
        foreach ($this->absent(static fn (string $leaf): bool => $values[$leaf] === null) as $path => $absent) {
            // @phpstan-ignore offsetAccess.notFound ($embeddables holds every embedded path)
            $held[$path] = $absent ? null : $this->embeddables[$path]->newInstanceWithoutConstructor();
        }

        foreach ($this->accessors as $name => $accessor) {
            // @phpstan-ignore offsetAccess.notFound ($accessors and $properties share their keys)
            $property = $this->properties[$name];
            // @phpstan-ignore offsetAccess.notFound ($held holds every embedded path)
            $embeddable = $property['embedded'] === null ? null : $held[$property['embedded']];

            if ($embeddable !== null) {
                // @phpstan-ignore offsetAccess.notFound (convertRow() gives a value for every mapped property)
                $accessor->setValue($embeddable, $values[$name]);
            } elseif ($property['embedded'] === null && $property['target'] === null) {
                // @phpstan-ignore offsetAccess.notFound (convertRow() gives a value for every mapped property)
                $accessor->setValue($entity, $values[$name]);
            }
        }

        foreach ($held as $path => $embeddable) {
            // @phpstan-ignore offsetAccess.notFound ($parents holds every embedded path)
            $parent = $this->parents[$path];
            // @phpstan-ignore offsetAccess.notFound ($held holds every embedded path)
            $owner = $parent === null ? $entity : $held[$parent];

            if ($owner !== null) {
                // @phpstan-ignore offsetAccess.notFound ($embeddedAccessors holds every embedded path)
                $this->embeddedAccessors[$path]->setValue($owner, $embeddable);
            }
        }

        return $entity;
    }

    /**
     * convertRow()'s values as database values: the snapshot a managed
     * entity's later values are compared against.
     *
     * @param array<string, mixed> $values
     * @return array<string, null|bool|int|float|string>
     */
    public function snapshot(array $values): array
    {
        $snapshot = [];

        foreach ($values as $name => $value) {
            // @phpstan-ignore offsetAccess.notFound (convertRow() keys its values by mapped property)
            $snapshot[$name] = $this->databaseValue($this->properties[$name], $value);
        }

        return $snapshot;
    }

    /**
     * The database value of every mapped property $entity holds now, each
     * admitted like a loaded value. A relationship holding an entity takes
     * that entity's identifier from $identify, or its Reference when an
     * insert of this flush generates it. An uninitialized relationship of a
     * managed entity keeps the foreign key of its $snapshot, so a
     * relationship that was never loaded is never written. A property of an
     * embeddable is read on the object its #[Embedded] property holds, and is
     * null when that property, or one enclosing it, holds null.
     *
     * @param array<string, null|bool|int|float|string>|null $snapshot the managed entity's snapshot, or null
     * @param Closure(object): (int|string|Reference|null) $identify a target's identifier, a Reference to the insert that generates it, or null when the manager does not hold the target
     * @return array<string, null|bool|int|float|string|Reference> property => database value
     * @throws InvalidEntityStateException for an uninitialized property, a relationship target the manager does not hold, or an embeddable of a nullable property whose properties, nested ones included, are all null
     * @throws MappingException for a value its property does not admit, such as a non-finite float
     */
    public function extract(object $entity, ?array $snapshot, Closure $identify): array
    {
        $values = [];
        $held = $this->held($entity);

        foreach ($this->accessors as $name => $accessor) {
            // @phpstan-ignore offsetAccess.notFound ($accessors and $properties share their keys)
            $property = $this->properties[$name];

            if ($property['embedded'] !== null) {
                $values[$name] = $this->leafValue($held, $name);

                continue;
            }

            if (!$accessor->isInitialized($entity)) {
                $values[$name] = $property['target'] !== null && $snapshot !== null
                    // @phpstan-ignore offsetAccess.notFound (a snapshot holds every mapped property)
                    ? $snapshot[$name]
                    : throw InvalidEntityStateException::uninitialized($this->class, $name);

                continue;
            }

            $values[$name] = $this->extractedValue($property, $accessor->getValue($entity), $identify);
        }

        $empty = $this->empty($held, $values);

        return $empty === null ? $values : throw InvalidEntityStateException::emptyEmbedded($this->class, $empty);
    }

    /**
     * The database value of an initialized property that is not part of an
     * embeddable: a relationship target's identifier or Reference, or the
     * converted value.
     *
     * @param PropertyMapping $property
     * @param Closure(object): (int|string|Reference|null) $identify
     * @throws InvalidEntityStateException for a relationship target the manager does not hold
     * @throws MappingException for a value its property does not admit
     */
    private function extractedValue(array $property, mixed $value, Closure $identify): null|bool|int|float|string|Reference
    {
        if ($property['target'] !== null && is_object($value)) {
            $value = $identify($value) ?? throw InvalidEntityStateException::relationTargetNotHeld($this->class, $property['name']);

            if ($value instanceof Reference) {
                return $value;
            }
        }

        return $this->databaseValue($property, $this->convert($property, $value));
    }

    /** Whether $property, a mapped property or a relationship of either kind, holds a value. */
    public function initialized(object $entity, string $property): bool
    {
        return $this->accessor($property)->isInitialized($entity);
    }

    /**
     * What an initialized relationship holds: a target or null, or the array
     * of a #[HasMany] or #[ManyToMany].
     *
     * @return object|array<array-key, mixed>|null
     */
    public function related(object $entity, string $property): object|array|null
    {
        /** @var object|array<array-key, mixed>|null a relationship property is typed with its target class, or array */
        return $this->accessor($property)->getValue($entity);
    }

    /**
     * @param array<string, null|bool|int|float|string> $values property => database value
     * @return array<string, null|bool|int|float|string> column => database value
     */
    public function row(array $values): array
    {
        $row = [];

        foreach ($values as $name => $value) {
            // @phpstan-ignore offsetAccess.notFound (extract() keys its values by mapped property)
            $row[$this->properties[$name]['column']] = $value;
        }

        return $row;
    }

    /**
     * The key an insert reported for the generated identifier, admitted
     * like a loaded int.
     *
     * @throws InvalidEntityStateException for null or any value an int property does not admit
     */
    public function generatedIdentifier(int|string|null $key): int
    {
        return ($key === null ? null : self::int($key))
            ?? throw InvalidEntityStateException::invalidGeneratedIdentifier($this->class);
    }

    /**
     * Writes a value the manager owns into its property: a generated
     * identifier or a version the flush wrote, or an eagerly loaded
     * relationship's target, null or list of targets.
     *
     * @param int|object|list<object>|null $value
     */
    public function assign(object $entity, string $property, int|object|array|null $value): void
    {
        $this->accessor($property)->setValue($entity, $value);
    }

    /**
     * Which #[Embedded] paths hold null: each one enclosed by a path that
     * does, and each nullable one whose properties, nested ones included,
     * are all null. A non-nullable one enclosed by a path that holds an
     * object always holds one too.
     *
     * @param Closure(string): bool $isNull whether the mapped property named is null
     * @return array<string, bool> by path, each enclosing one first
     */
    private function absent(Closure $isNull): array
    {
        $absent = [];

        foreach ($this->embeddeds as $path => $embedded) {
            // @phpstan-ignore offsetAccess.notFound ($parents holds every embedded path)
            $parent = $this->parents[$path];
            // @phpstan-ignore offsetAccess.notFound ($embeddeds lists each enclosing path before those it encloses)
            $enclosed = $parent !== null && $absent[$parent];
            // @phpstan-ignore offsetAccess.notFound ($leaves holds every embedded path)
            $absent[$path] = $enclosed || ($embedded['nullable'] && array_all($this->leaves[$path], $isNull));
        }

        return $absent;
    }

    /**
     * The object each #[Embedded] path holds, or null: with $root null, every
     * path of the entity $holder; otherwise $root, which holds $holder, and
     * every path it encloses.
     *
     * @return array<string, object|null> by path, each enclosing one first
     * @throws InvalidEntityStateException for an uninitialized #[Embedded] property
     */
    private function held(object $holder, ?string $root = null): array
    {
        /** @var array<string, object|null> $held */
        $held = [];

        if ($root !== null) {
            $held[$root] = $holder;
        }

        foreach (array_keys($this->embeddeds) as $path) {
            if ($root !== null && !str_starts_with($path, "{$root}.")) {
                continue;
            }

            // @phpstan-ignore offsetAccess.notFound ($parents holds every embedded path)
            $parent = $this->parents[$path];
            // @phpstan-ignore offsetAccess.notFound ($embeddeds lists each enclosing path before those it encloses, and a root's paths start below it)
            $owner = $parent === null ? $holder : $held[$parent];
            // @phpstan-ignore offsetAccess.notFound ($embeddedAccessors holds every embedded path)
            $accessor = $this->embeddedAccessors[$path];

            if ($owner !== null && !$accessor->isInitialized($owner)) {
                throw InvalidEntityStateException::uninitialized($this->class, $path);
            }

            /** @var object|null $value an #[Embedded] property is typed with its #[Embeddable] class, nullable or not */
            $value = $owner === null ? null : $accessor->getValue($owner);
            $held[$path] = $value;
        }

        return $held;
    }

    /**
     * The database value of the embeddable property $name, read on the
     * object held() found for its #[Embedded] path: null when that holds
     * null.
     *
     * @param array<string, object|null> $held
     * @throws InvalidEntityStateException for an uninitialized property
     * @throws MappingException for a value its property does not admit
     */
    private function leafValue(array $held, string $name): null|bool|int|float|string
    {
        // @phpstan-ignore offsetAccess.notFound (both callers pass only mapped #[Embedded] leaves)
        $property = $this->properties[$name];
        // @phpstan-ignore offsetAccess.invalidOffset, offsetAccess.notFound (both callers pass only #[Embedded] leaves, whose embedded path held() answers)
        $owner = $held[$property['embedded']];
        // @phpstan-ignore offsetAccess.notFound (both callers pass only mapped #[Embedded] leaves)
        $accessor = $this->accessors[$name];

        if ($owner === null) {
            return null;
        }

        if (!$accessor->isInitialized($owner)) {
            throw InvalidEntityStateException::uninitialized($this->class, $name);
        }

        return $this->databaseValue($property, $this->convert($property, $accessor->getValue($owner)));
    }

    /**
     * The first nullable #[Embedded] path in $held that holds an object
     * whose properties, nested ones included, are all null, which would load
     * back as null; null when there is none.
     *
     * @param array<string, object|null> $held
     * @param array<string, mixed> $values property => database value
     */
    private function empty(array $held, array $values): ?string
    {
        return array_find_key(
            $held,
            fn (?object $object, string $path): bool => $object !== null
                // @phpstan-ignore offsetAccess.notFound (held() keys its objects by embedded path)
                && $this->embeddeds[$path]['nullable']
                // @phpstan-ignore offsetAccess.notFound, offsetAccess.notFound (held() keys its objects by embedded path, and callers give a value for each leaf)
                && array_all($this->leaves[$path], static fn (string $leaf): bool => $values[$leaf] === null),
        );
    }

    private function accessor(string $property): ReflectionProperty
    {
        return $this->accessors[$property]
            ?? $this->inverseAccessors[$property]
            ?? $this->joinAccessors[$property]
            ?? throw MappingException::unknownProperty($this->class, $property);
    }

    /**
     * @return PropertyMapping
     */
    private function property(string $property): array
    {
        return $this->properties[$property] ?? throw match (true) {
            isset($this->leaves[$property]) => MappingException::embeddedValue($this->class, $property, $this->leaves[$property]),
            isset($this->inverses[$property]), isset($this->joins[$property]) => MappingException::notAColumn($this->class, $property),
            default => MappingException::unknownProperty($this->class, $property),
        };
    }

    /**
     * @param array<string, mixed> $row
     * @param PropertyMapping $property
     */
    private function read(array $row, array $property): mixed
    {
        if (!array_key_exists($property['column'], $row)) {
            throw MappingException::missingColumn($this->class, $property['name'], $property['column']);
        }

        return $row[$property['column']];
    }

    /**
     * @param PropertyMapping $property
     */
    private function convert(array $property, mixed $value): mixed
    {
        $enum = $property['enum'];

        if ($value === null) {
            return $property['nullable']
                ? null
                : throw MappingException::invalidValue(
                    $this->class,
                    $property['name'],
                    $this->table,
                    $property['column'],
                    $this->expected($property),
                    $value,
                );
        }

        if ($property['type'] === 'converted') {
            return $this->converted($property, $value);
        }

        if ($enum !== null && $value instanceof $enum) {
            return $value;
        }

        $converted = match ($property['type']) {
            'string' => is_string($value) ? $value : null,
            'int' => self::int($value),
            'float' => self::float($value),
            'bool' => self::bool($value),
            'timestamp' => self::timestamp($value),
            'date' => self::date($value),
            'json' => $this->json($value),
            'jsonObject' => $this->jsonObject($value, false),
            'jsonObjectOrList' => $this->jsonObject($value, true),
        };

        if ($converted === null) {
            throw MappingException::invalidValue(
                $this->class,
                $property['name'],
                $this->table,
                $property['column'],
                $this->expected($property),
                $value,
            );
        }

        if ($enum === null) {
            return $converted;
        }

        /** @var int|string $converted a backed enum's type is its backing type */
        return $enum::tryFrom($converted)
            ?? throw MappingException::unknownEnumCase(
                $this->class,
                $property['name'],
                $this->table,
                $property['column'],
                $enum,
                $value,
            );
    }

    /**
     * A converted value of an instance of the declared class goes through
     * fromDatabase(), and the result must be one; an instance passes as it is.
     * A #[BelongsTo] takes its target identifier's database value instead,
     * the form every foreign key, snapshot and identity-map key holds.
     *
     * @param PropertyMapping $property
     */
    private function converted(array $property, mixed $value): object|int|float|string|bool
    {
        $name = $property['name'];
        // @phpstan-ignore offsetAccess.notFound (a converted property has a value class and a converter)
        $class = $this->valueClasses[$name];
        $object = $value;

        if (is_int($value) || is_float($value) || is_string($value) || is_bool($value)) {
            try {
                // @phpstan-ignore offsetAccess.notFound (a converted property has a value class and a converter)
                $object = $this->converters[$name]->fromDatabase($value);
            } catch (Throwable $e) {
                throw MappingException::invalidValue($this->class, $name, $this->table, $property['column'], $this->expected($property), $value, $e);
            }
        }

        if (!$object instanceof $class) {
            throw MappingException::invalidValue($this->class, $name, $this->table, $property['column'], $this->expected($property), $object);
        }

        // @phpstan-ignore offsetAccess.notFound (a converted property has a value class and a converter)
        return $property['target'] === null ? $object : $this->converters[$name]->toDatabase($object);
    }

    /**
     * The identity-map key of an identifier's converted value: its database
     * value, which a converted identifier's converter must write as an int
     * or a string.
     *
     * @param PropertyMapping $property
     */
    private function key(array $property, mixed $converted): int|string
    {
        $key = $this->databaseValue($property, $converted);

        return is_int($key) || is_string($key)
            ? $key
            : throw MappingException::invalidValue(
                $this->class,
                $property['name'],
                $this->table,
                $property['column'],
                'an identifier whose database value is an int or a string',
                $key,
            );
    }

    /**
     * @param PropertyMapping $property
     */
    private function databaseValue(array $property, mixed $converted): null|bool|int|float|string
    {
        if ($property['converter'] !== null && is_object($converted)) {
            // @phpstan-ignore offsetAccess.notFound (a converted property has a converter)
            return $this->converters[$property['name']]->toDatabase($converted);
        }

        /** @var null|bool|int|float|string|BackedEnum|DateTimeImmutable|Date|stdClass|array<array-key, mixed> $converted */
        return match (true) {
            $converted instanceof BackedEnum => $converted->value,
            $converted instanceof DateTimeImmutable => self::utc($converted),
            $converted instanceof Date => (string) $converted,
            is_array($converted), $converted instanceof stdClass => json_encode($converted, self::JSON_ENCODE, $this->jsonDepth),
            default => $converted,
        };
    }

    /**
     * The canonical spelling alone: a leading "-" but no "+", whitespace,
     * leading zero, fraction or exponent, and nothing outside PHP's int
     * range.
     */
    private static function int(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        return is_string($value) && (string) (int) $value === $value ? (int) $value : null;
    }

    private static function float(mixed $value): ?float
    {
        $float = is_int($value) || is_float($value) || (is_string($value) && is_numeric($value)) ? (float) $value : null;

        return $float !== null && is_finite($float) ? $float : null;
    }

    private static function bool(mixed $value): ?bool
    {
        return match (true) {
            is_bool($value) => $value,
            $value === 1, $value === '1' => true,
            $value === 0, $value === '0' => false,
            default => null,
        };
    }

    /**
     * An instance is admitted when its UTC value is inside the string domain,
     * which bounds the year to 0001-9999. A string is parsed as UTC with a
     * zero-padded fraction, since PostgreSQL omits a zero fraction and PHP's
     * "u" needs one digit or more; any parse warning, such as for a day,
     * hour or second that does not exist, refuses it.
     */
    private static function timestamp(mixed $value): ?DateTimeImmutable
    {
        if ($value instanceof DateTimeImmutable) {
            return preg_match(self::TIMESTAMP, self::utc($value)) === 1 ? $value : null;
        }

        if (!is_string($value) || preg_match(self::TIMESTAMP, $value) !== 1) {
            return null;
        }

        $timestamp = DateTimeImmutable::createFromFormat(
            '!Y-m-d H:i:s.u',
            str_pad(strlen($value) === 19 ? "{$value}." : $value, 26, '0'),
            new DateTimeZone('UTC'),
        );

        return $timestamp !== false && DateTimeImmutable::getLastErrors() === false ? $timestamp : null;
    }

    /** Date::fromString() alone decides which strings are dates. */
    private static function date(mixed $value): ?Date
    {
        if ($value instanceof Date) {
            return $value;
        }

        if (!is_string($value)) {
            return null;
        }

        try {
            return Date::fromString($value);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * A string is JSON text, decoded into an array or refused; the array
     * either way is admitted only when json_encode() writes it and
     * json_decode() reads it back, so databaseValue() cannot fail on it.
     *
     * @return array<array-key, mixed>|null
     */
    private function json(mixed $value): ?array
    {
        if (is_string($value)) {
            try {
                $value = json_decode($value, true, $this->jsonDepth + 1, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                return null;
            }
        }

        return is_array($value) && self::jsonContainer($value, $this->jsonDepth, false) ? $value : null;
    }

    /**
     * json() for a property that keeps JSON objects: a string is decoded
     * with every object a stdClass, and the value either way is admitted
     * only when it is a stdClass, or a list where $list allows one, that
     * json_encode() writes and json_decode() reads back as itself.
     *
     * @return stdClass|list<mixed>|null
     */
    private function jsonObject(mixed $value, bool $list): stdClass|array|null
    {
        if (is_string($value)) {
            try {
                $value = json_decode($value, false, $this->jsonDepth + 1, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                return null;
            }
        }

        $admitted = self::isStdClass($value) || ($list && is_array($value) && array_is_list($value));

        /** @var stdClass|list<mixed> $value */
        return $admitted && self::jsonContainer($value, $this->jsonDepth, true) ? $value : null;
    }

    /**
     * Whether every key of $container and of the containers nested in it is
     * an int or a UTF-8 string, every leaf is null, a bool, an int, a finite
     * float or a UTF-8 string, and the nesting is at most $levels containers
     * deep. With $objects, a nested container is a list or an exact
     * stdClass, so json_decode() without assoc reads each back as itself,
     * and a property name json_encode() skips, one starting with NUL, is
     * refused; without, a nested container is an array of any keys.
     *
     * @param stdClass|array<array-key, mixed> $container
     */
    private static function jsonContainer(stdClass|array $container, int $levels, bool $objects): bool
    {
        if ($levels < 1) {
            return false;
        }

        foreach ((array) $container as $key => $value) {
            $named = is_int($key) || (preg_match('//u', $key) === 1 && !($objects && str_starts_with($key, "\0")));
            $admitted = $named && match (true) {
                $value === null, is_bool($value), is_int($value) => true,
                is_float($value) => is_finite($value),
                is_string($value) => preg_match('//u', $value) === 1,
                is_array($value) => (!$objects || array_is_list($value)) && self::jsonContainer($value, $levels - 1, $objects),
                $objects && self::isStdClass($value) => self::jsonContainer($value, $levels - 1, true),
                default => false,
            };

            if (!$admitted) {
                return false;
            }
        }

        return true;
    }

    /** @phpstan-assert-if-true stdClass $value */
    private static function isStdClass(mixed $value): bool
    {
        return is_object($value) && $value::class === stdClass::class;
    }

    /** @return class-string the class a converted property's declared type names */
    private static function className(ReflectionProperty $property): string
    {
        $type = $property->getType();

        /** @var class-string MetadataRegistry admits a converter only on a property typed with one class */
        return $type instanceof ReflectionNamedType ? $type->getName() : '';
    }

    /**
     * The identifier property of an entity class, as MetadataRegistry picks
     * it: the one carrying #[Id], or else the one named id.
     *
     * @param class-string $class
     */
    private static function identifierOf(string $class): ReflectionProperty
    {
        foreach (new ReflectionClass($class)->getProperties() as $property) {
            if ($property->getAttributes(Id::class) !== []) {
                return $property;
            }
        }

        return new ReflectionProperty($class, 'id');
    }

    private static function utc(DateTimeImmutable $value): string
    {
        return $value->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }

    /**
     * @param PropertyMapping $property
     */
    private function expected(array $property): string
    {
        $shape = match ($property['type']) {
            'string' => 'a string',
            'int' => 'an int or its canonical decimal string',
            'float' => 'a finite int, float or numeric string',
            'bool' => 'a bool, 0, 1, "0" or "1"',
            'timestamp' => 'a DateTimeImmutable, or a UTC "Y-m-d H:i:s" string with up to six fraction digits and no offset, in UTC years 0001 to 9999',
            'date' => 'a ' . Date::class . ', or a "Y-m-d" string naming a day that exists in years 0001 to 9999',
            'json' => 'an array of null, bool, int, finite float, UTF-8 string and nested array values at most '
                . $this->jsonDepth . ' levels deep, or the JSON text of one',
            'jsonObject' => 'a ' . stdClass::class . ' of null, bool, int, finite float, UTF-8 string, list and nested '
                . stdClass::class . ' values at most ' . $this->jsonDepth . ' levels deep, or the JSON text of a JSON object',
            'jsonObjectOrList' => 'a ' . stdClass::class . ' or a list of null, bool, int, finite float, UTF-8 string, list and '
                . stdClass::class . ' values at most ' . $this->jsonDepth . ' levels deep, or the JSON text of a JSON object or array',
            // @phpstan-ignore offsetAccess.notFound (a converted property has a value class)
            'converted' => "a {$this->valueClasses[$property['name']]}, or a database value {$property['converter']}::fromDatabase() "
                . 'reads as one',
        };

        if ($property['enum'] !== null) {
            $shape = "a {$property['enum']} case or its backing value as {$shape}";
        }

        return $property['nullable'] ? "{$shape}, or null" : $shape;
    }
}
