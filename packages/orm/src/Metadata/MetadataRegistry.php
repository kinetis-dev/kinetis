<?php

declare(strict_types=1);

namespace Kinetis\Orm\Metadata;

use BackedEnum;
use DateTimeImmutable;
use Kinetis\Orm\Attributes\BelongsTo;
use Kinetis\Orm\Attributes\Column;
use Kinetis\Orm\Attributes\Embeddable;
use Kinetis\Orm\Attributes\Embedded;
use Kinetis\Orm\Attributes\Entity;
use Kinetis\Orm\Attributes\HasMany;
use Kinetis\Orm\Attributes\HasOne;
use Kinetis\Orm\Attributes\Id;
use Kinetis\Orm\Attributes\ManyToMany;
use Kinetis\Orm\Attributes\Transient;
use Kinetis\Orm\Attributes\Version;
use Kinetis\Orm\Converter;
use Kinetis\Orm\Date;
use Kinetis\Orm\Exception\MappingException;
use ReflectionClass;
use ReflectionEnum;
use ReflectionNamedType;
use ReflectionProperty;
use ReflectionUnionType;
use stdClass;

/**
 * The mapping of an explicit set of entity classes, held as plain data:
 * class names, table and column names, type names and flags.
 * toArray() is exactly what fromArray() accepts, so a build step can export
 * the mapping and a worker can load it without scanning a directory.
 *
 * Both constructors reflect each named class and validate it against its
 * current source, so a registry never describes a class as it no longer
 * is. Nothing is cached beyond the instance.
 *
 * A #[BelongsTo] property maps its foreign-key column: its target is an
 * entity of the same registry, and its type is that target's identifier
 * type. A #[HasOne] or #[HasMany] property maps no column and is listed
 * among the inverses instead: its target is an entity of the same registry
 * whose #[BelongsTo] property mappedBy references the declaring class.
 *
 * A #[ManyToMany] property maps no column either and is listed among the
 * joins. An owning one names its join table and both join columns; an
 * inverse one names the owning property with mappedBy and takes that join
 * table with its columns swapped, so both sides read the same rows from
 * their own end.
 *
 * A property declared with any other single class, nullable or not, maps
 * one column only through #[Column(converter: ...)]: its type is
 * converted, and the converter's class name is recorded with it. A class
 * carrying #[Embeddable] maps several columns through #[Embedded] instead,
 * as described below. A #[BelongsTo] property
 * takes its target identifier's type and converter.
 *
 * A property declared exactly DateTimeImmutable, nullable or not, has the
 * type timestamp; DateTime, DateTimeInterface and subclasses of
 * DateTimeImmutable are refused as declared types. A property declared
 * exactly Kinetis\Orm\Date, nullable or not, has the type date. A property
 * declared array, nullable or not, has the type json unless #[HasMany] or
 * #[ManyToMany] makes it a relationship collection. A property declared
 * exactly stdClass, nullable or not, has the type jsonObject, and one
 * declared array|stdClass, nullable or not, has the type jsonObjectOrList;
 * no other union is mapped.
 *
 * Every entity lives on one named connection, `default` unless #[Entity]
 * names another, and a relationship of any kind joins two entities of the
 * same connection: joins, loads and flushes never span databases.
 *
 * An owned inverse relationship is the aggregate ownership edge to its
 * target. Each entity class is the target of at most one of them, so one
 * mapping alone decides how a row is discovered, removed and orphaned.
 *
 * A #[Transient] property appears nowhere in the mapping. It declares a
 * default value, which a loaded entity keeps, and carries no other
 * attribute of this package.
 *
 * An #[Embedded] property is listed among the embeddeds with its
 * #[Embeddable] class, and maps no column itself: each non-static property
 * of that class is a mapped property named "{embedded}.{property}", whose
 * embedded key names the #[Embedded] property and whose column is the
 * prefix followed by the property's own column name. A property of an
 * #[Embeddable] class may itself be #[Embedded]: it is listed among the
 * embeddeds under its path, such as "address.geo", after the one that
 * encloses it, and its properties are named and prefixed from it in turn,
 * such as "address.geo.lat" mapping address_geo_lat.
 *
 * @phpstan-type PropertyMapping array{name: string, column: string, type: 'string'|'int'|'float'|'bool'|'timestamp'|'date'|'json'|'jsonObject'|'jsonObjectOrList'|'converted', nullable: bool, enum: class-string<BackedEnum>|null, target: class-string|null, converter: class-string<Converter<object>>|null, embedded: string|null}
 * @phpstan-type EmbeddedMapping array{name: string, class: class-string, nullable: bool}
 * @phpstan-type InverseMapping array{name: string, kind: 'hasOne'|'hasMany', target: class-string, mappedBy: string, nullable: bool, owned: bool}
 * @phpstan-type JoinMapping array{name: string, target: class-string, table: string, joinColumn: string, inverseJoinColumn: string, mappedBy: string|null}
 * @phpstan-type EntityMapping array{class: class-string, table: string, connection: string, id: string, generated: bool, version: string|null, properties: list<PropertyMapping>, inverses: list<InverseMapping>, joins: list<JoinMapping>, embeddeds: list<EmbeddedMapping>}
 * @psalm-type PropertyMapping = array{name: string, column: string, type: 'string'|'int'|'float'|'bool'|'timestamp'|'date'|'json'|'jsonObject'|'jsonObjectOrList'|'converted', nullable: bool, enum: class-string<BackedEnum>|null, target: class-string|null, converter: class-string<Converter<object>>|null, embedded: string|null}
 * @psalm-type EmbeddedMapping = array{name: string, class: class-string, nullable: bool}
 * @psalm-type InverseMapping = array{name: string, kind: 'hasOne'|'hasMany', target: class-string, mappedBy: string, nullable: bool, owned: bool}
 * @psalm-type JoinMapping = array{name: string, target: class-string, table: string, joinColumn: string, inverseJoinColumn: string, mappedBy: string|null}
 * @psalm-type EntityMapping = array{class: class-string, table: string, connection: string, id: string, generated: bool, version: string|null, properties: list<PropertyMapping>, inverses: list<InverseMapping>, joins: list<JoinMapping>, embeddeds: list<EmbeddedMapping>}
 */
final readonly class MetadataRegistry
{
    private const string IDENTIFIER = '[A-Za-z_][A-Za-z0-9_]*';

    /**
     * No uppercase and no underscore, so a host that derives uppercased,
     * underscore-separated configuration keys from a name never derives
     * the same keys from two names.
     */
    private const string CONNECTION = '/^[a-z][a-z0-9]*$/D';

    /**
     * The one name whose scoped DB_NAME key, DB_APP_NAME, is also a key of
     * the default connection.
     */
    private const string RESERVED_CONNECTION = 'app';

    private const array SCALAR_TYPES = ['string', 'int', 'float', 'bool'];

    private const string CARRIES_ID = 'it also carries #[Id]';

    private const string CARRIES_VERSION = 'it also carries #[Version]';

    private const array RELATIONSHIPS = [BelongsTo::class, HasOne::class, HasMany::class, ManyToMany::class];

    /** Every other property attribute of this package, none of which a #[Transient] property may carry. */
    private const array MAPPING_ATTRIBUTES = [
        'Id' => Id::class,
        'Column' => Column::class,
        'Version' => Version::class,
        'BelongsTo' => BelongsTo::class,
        'HasOne' => HasOne::class,
        'HasMany' => HasMany::class,
        'ManyToMany' => ManyToMany::class,
        'Embedded' => Embedded::class,
    ];

    /**
     * @param list<EntityMapping> $entities ordered by class name
     */
    private function __construct(private array $entities) {}

    /**
     * Maps every listed class, which must carry #[Entity]. The order of
     * $classes does not affect toArray().
     *
     * @param iterable<mixed> $classes
     * @throws MappingException
     */
    public static function fromClasses(iterable $classes): self
    {
        $entities = [];

        foreach ($classes as $class) {
            if (!is_string($class) || !class_exists($class)) {
                throw MappingException::notAClass($class);
            }

            $mapping = self::entity(new ReflectionClass($class));

            if (isset($entities[$mapping['class']])) {
                throw MappingException::duplicateEntity($mapping['class']);
            }

            $entities[$mapping['class']] = $mapping;
        }

        ksort($entities, SORT_STRING);

        // A relationship's target and type, and an inverse relationship's
        // mappedBy property, resolve once every class is mapped. $owned
        // holds the one owned inverse each target class may have, so the
        // second one is refused whichever class declares it.
        $owned = [];

        foreach ($entities as $class => $mapping) {
            foreach ($mapping['properties'] as $i => $property) {
                if ($property['target'] === null) {
                    continue;
                }

                $target = $entities[$property['target']] ?? throw MappingException::relationship(
                    $class,
                    $property['name'],
                    "{$property['target']} is not an entity in this MetadataRegistry",
                );
                $crossing = self::crossing($mapping, $target);

                if ($crossing !== null) {
                    throw MappingException::relationship($class, $property['name'], $crossing);
                }

                // @phpstan-ignore offsetAccess.notFound (entity() picks the identifier among the mapped properties)
                $identifier = array_column($target['properties'], null, 'name')[$target['id']];
                /** @var 'int'|'string'|'converted' $type an identifier is typed int or string, or converted */
                $type = $identifier['type'];
                $property['type'] = $type;
                $property['converter'] = $identifier['converter'];
                $mapping['properties'][$i] = $property;
            }

            foreach ($mapping['inverses'] as $inverse) {
                $target = $entities[$inverse['target']] ?? throw MappingException::inverse(
                    $class,
                    $inverse['name'],
                    "{$inverse['target']} is not an entity in this MetadataRegistry",
                );
                $mappedBy = $inverse['mappedBy'];
                $owning = array_column($target['properties'], null, 'name')[$mappedBy] ?? null;
                $reason = self::crossing($mapping, $target) ?? match (true) {
                    $owning === null => "mappedBy names \"{$mappedBy}\", which is not a mapped property of {$target['class']}",
                    $owning['target'] === null => "mappedBy names {$target['class']}::\${$mappedBy}, which is not a #[BelongsTo] relationship",
                    $owning['target'] !== $class => "mappedBy names {$target['class']}::\${$mappedBy}, which references {$owning['target']}, not {$class}",
                    default => null,
                };

                if ($reason !== null) {
                    throw MappingException::inverse($class, $inverse['name'], $reason);
                }

                if (!$inverse['owned']) {
                    continue;
                }

                [$ownerClass, $ownerProperty, $ownerMappedBy] = $owned[$inverse['target']] ?? [null, null, null];

                if ($ownerClass !== null) {
                    throw MappingException::inverse($class, $inverse['name'], $ownerMappedBy === $mappedBy
                        ? "it and {$ownerClass}::\${$ownerProperty} both own {$target['class']}::\${$mappedBy}, and one "
                            . '#[BelongsTo] property has at most one owned inverse relationship'
                        : "{$target['class']} is already owned through {$ownerClass}::\${$ownerProperty}, and an entity "
                            . 'class has at most one owned inverse relationship in a MetadataRegistry');
                }

                $owned[$inverse['target']] = [$class, $inverse['name'], $mappedBy];
            }

            foreach ($mapping['joins'] as $i => $join) {
                $target = $entities[$join['target']] ?? throw MappingException::join(
                    $class,
                    $join['name'],
                    "{$join['target']} is not an entity in this MetadataRegistry",
                );
                $crossing = self::crossing($mapping, $target);

                if ($crossing !== null) {
                    throw MappingException::join($class, $join['name'], $crossing);
                }

                $mappedBy = $join['mappedBy'];

                if ($mappedBy === null) {
                    continue;
                }

                $owning = array_column($target['joins'], null, 'name')[$mappedBy] ?? null;
                $reason = match (true) {
                    $owning === null => "mappedBy names \"{$mappedBy}\", which is not a #[ManyToMany] property of {$target['class']}",
                    $owning['mappedBy'] !== null => "mappedBy names {$target['class']}::\${$mappedBy}, which is itself an inverse "
                        . '#[ManyToMany] relationship',
                    $owning['target'] !== $class => "mappedBy names {$target['class']}::\${$mappedBy}, which references "
                        . "{$owning['target']}, not {$class}",
                    default => null,
                };

                if ($reason !== null) {
                    throw MappingException::join($class, $join['name'], $reason);
                }

                // The owning property alone names the table: this end reads
                // it with its two columns swapped.
                $mapping['joins'][$i] = [
                    'name' => $join['name'],
                    'target' => $join['target'],
                    'table' => $owning['table'],
                    'joinColumn' => $owning['inverseJoinColumn'],
                    'inverseJoinColumn' => $owning['joinColumn'],
                    'mappedBy' => $mappedBy,
                ];
            }

            $entities[$class] = $mapping;
        }

        return new self(array_values($entities));
    }

    /**
     * Accepts only an array toArray() would write for the classes it names
     * as they are declared now: a missing or extra field, a wrong type, an
     * unknown class, a duplicate entry or a mapping the class no longer
     * produces is rejected. Only the named classes are reflected.
     *
     * @param array<array-key, mixed> $data
     * @throws MappingException
     */
    public static function fromArray(array $data): self
    {
        $entries = $data['entities'] ?? null;

        if (array_keys($data) !== ['entities'] || !is_array($entries) || !array_is_list($entries)) {
            throw MappingException::malformedMetadata('it must hold exactly one "entities" list');
        }

        $classes = [];

        foreach ($entries as $entry) {
            if (!is_array($entry) || !is_string($entry['class'] ?? null)) {
                throw MappingException::malformedMetadata('every entry needs a "class" string');
            }

            $classes[] = $entry['class'];
        }

        $registry = self::fromClasses($classes);

        foreach ($registry->entities as $i => $current) {
            // @phpstan-ignore offsetAccess.notFound (fromClasses() maps each of $classes once, so the lists have one count)
            if ($entries[$i] !== $current) {
                // @phpstan-ignore offsetAccess.notFound (fromClasses() maps each of $classes once, so the lists have one count)
                throw MappingException::staleMetadata($classes[$i]);
            }
        }

        return $registry;
    }

    /**
     * @return array{entities: list<EntityMapping>}
     */
    public function toArray(): array
    {
        return ['entities' => $this->entities];
    }

    /**
     * Every connection an entity declares, each once, in byte order.
     *
     * @return list<string>
     */
    public function connections(): array
    {
        $connections = array_unique(array_column($this->entities, 'connection'));
        sort($connections, SORT_STRING);

        return $connections;
    }

    /**
     * @param class-string $class
     * @throws MappingException when $class is not an entity in this registry
     */
    public function connectionFor(string $class): string
    {
        foreach ($this->entities as $mapping) {
            if ($mapping['class'] === $class) {
                return $mapping['connection'];
            }
        }

        throw MappingException::unregisteredEntity($class);
    }

    /**
     * Why a relationship from $source to $target is refused for crossing
     * connections, or null when both live on one.
     *
     * @param EntityMapping $source
     * @param EntityMapping $target
     */
    private static function crossing(array $source, array $target): ?string
    {
        if ($source['connection'] === $target['connection']) {
            return null;
        }

        return "{$source['class']} is on the \"{$source['connection']}\" connection and {$target['class']} on the "
            . "\"{$target['connection']}\" connection, and a relationship never spans two connections";
    }

    /**
     * @param ReflectionClass<object> $class
     * @return EntityMapping
     */
    private static function entity(ReflectionClass $class): array
    {
        $name = $class->getName();
        $attribute = $class->getAttributes(Entity::class)[0] ?? null;

        if ($attribute === null) {
            throw MappingException::notAnEntity($name);
        }

        $parent = $class->getParentClass();
        $reason = match (true) {
            $class->isEnum() => 'it is an enum',
            $class->isAbstract() => 'it is abstract',
            $class->isAnonymous() => 'it is an anonymous class',
            $parent !== false => "it extends {$parent->getName()}, and an entity has no parent class",
            default => null,
        };

        if ($reason !== null) {
            throw MappingException::unsupportedEntity($name, $reason);
        }

        $entity = $attribute->newInstance();
        $table = $entity->table ?? self::snakeCase($class->getShortName());

        if (preg_match('/^' . self::IDENTIFIER . '(\.' . self::IDENTIFIER . ')*$/D', $table) !== 1) {
            throw MappingException::invalidTable($name, $table);
        }

        if (preg_match(self::CONNECTION, $entity->connection) !== 1) {
            throw MappingException::invalidConnection($name, $entity->connection);
        }

        if ($entity->connection === self::RESERVED_CONNECTION) {
            throw MappingException::reservedConnection($name, $entity->connection);
        }

        /** @var array<string, PropertyMapping> $properties */
        $properties = [];
        $inverses = [];
        $joins = [];
        $embeddeds = [];
        $columns = [];
        $ids = [];
        $versions = [];
        $generated = false;

        foreach ($class->getProperties() as $property) {
            if ($property->isStatic() || self::transient($name, $property)) {
                continue;
            }

            $type = self::type($name, $property);
            $embedded = ($property->getAttributes(Embedded::class)[0] ?? null)?->newInstance();

            if ($embedded !== null) {
                [$containers, $leaves] = self::embedded($name, $name, $property, $type, $embedded, $property->getName(), '', []);
                array_push($embeddeds, ...$containers);

                foreach ($leaves as $leaf) {
                    self::addColumn($name, $leaf, $columns, $properties);
                }

                continue;
            }

            $join = $type instanceof ReflectionNamedType ? self::join($name, $property, $type) : null;

            if ($join !== null) {
                $joins[] = $join;

                continue;
            }

            $inverse = $type instanceof ReflectionNamedType ? self::inverse($name, $property, $type) : null;

            if ($inverse !== null) {
                $inverses[] = $inverse;

                continue;
            }

            $mapping = self::property($name, $property, $type);
            self::addColumn($name, $mapping, $columns, $properties);
            $marker = $property->getAttributes(Id::class)[0] ?? null;

            if ($marker !== null) {
                $ids[] = $mapping['name'];
                $generated = $marker->newInstance()->generated;
            }

            if ($property->getAttributes(Version::class) !== []) {
                $versions[] = $mapping['name'];
            }
        }

        $id = match (count($ids)) {
            0 => isset($properties['id'])
                ? 'id'
                : throw MappingException::identifier($name, 'no property carries #[Id] and none is named "id"'),
            1 => $ids[0],
            default => throw MappingException::identifier($name, 'more than one property carries #[Id]: ' . implode(', ', $ids)),
        };

        if (
            // @phpstan-ignore offsetAccess.notFound (entity() picks the identifier among the mapped properties)
            $properties[$id]['enum'] !== null
            || $properties[$id]['target'] !== null
            || !in_array($properties[$id]['type'], ['int', 'string', 'converted'], true)
        ) {
            throw MappingException::identifier(
                $name,
                "the identifier property \"{$id}\" must be typed int or string, or a class with a #[Column] converter",
            );
        }

        if ($generated && ($properties[$id]['type'] !== 'int' || !$properties[$id]['nullable'])) {
            throw MappingException::identifier($name, "the generated identifier property \"{$id}\" must be typed ?int");
        }

        if ($generated && $class->getProperty($id)->isReadOnly()) {
            throw MappingException::identifier($name, "the generated identifier property \"{$id}\" is readonly, and the ORM assigns it after the INSERT");
        }

        $version = match (count($versions)) {
            0 => null,
            1 => $versions[0],
            default => throw MappingException::version($name, 'more than one property carries #[Version]: ' . implode(', ', $versions)),
        };

        if ($version === $id) {
            throw MappingException::version($name, "the identifier property \"{$id}\" cannot also be the version");
        }

        // @phpstan-ignore offsetAccess.notFound (the version is one of the mapped properties)
        $mapping = $version === null ? null : $properties[$version];

        if ($mapping !== null && ($mapping['type'] !== 'int' || $mapping['nullable'] || $mapping['enum'] !== null)) {
            throw MappingException::version($name, "the version property \"{$version}\" must be typed int");
        }

        if ($version !== null && $class->getProperty($version)->isReadOnly()) {
            throw MappingException::version($name, "the version property \"{$version}\" is readonly, and the ORM assigns it after every flush");
        }

        return [
            'class' => $name,
            'table' => $table,
            'connection' => $entity->connection,
            'id' => $id,
            'generated' => $generated,
            'version' => $version,
            'properties' => array_values($properties),
            'inverses' => $inverses,
            'joins' => $joins,
            'embeddeds' => $embeddeds,
        ];
    }

    /**
     * Adds $mapping to $properties, refusing a column another mapped
     * property of the entity already maps.
     *
     * @param PropertyMapping $mapping
     * @param array<string, string> $columns lowercased column => the property mapping it
     * @param array<string, PropertyMapping> $properties
     */
    private static function addColumn(string $class, array $mapping, array &$columns, array &$properties): void
    {
        $key = strtolower($mapping['column']);

        if (isset($columns[$key])) {
            throw MappingException::duplicateColumn($class, $columns[$key], $mapping['name'], $mapping['column']);
        }

        $columns[$key] = $mapping['name'];
        $properties[$mapping['name']] = $mapping;
    }

    /**
     * An #[Embedded] property and the mapped property of each non-static
     * property of its #[Embeddable] class, named "{path}.{property}" and
     * mapped to the prefix followed by its own column name. A property of
     * the embeddable maps like an entity column, and carries no other
     * attribute of this package than #[Column], or #[Embedded] when it holds
     * another #[Embeddable] class: that one is listed after it with the path
     * "{path}.{property}", and its columns take both prefixes in turn. An
     * #[Embeddable] class never encloses itself, directly or through
     * another.
     *
     * @param string $entity the entity class whose columns these are
     * @param string $class the class declaring $property: the entity, or the enclosing #[Embeddable] class
     * @param string $outerPrefix the prefixes of the enclosing #[Embedded] properties
     * @param list<class-string> $within the enclosing #[Embeddable] classes, outermost first
     * @return array{list<EmbeddedMapping>, list<PropertyMapping>} this property and every one nested in it, outermost first, and every mapped property in declaration order
     */
    private static function embedded(
        string $entity,
        string $class,
        ReflectionProperty $property,
        ReflectionNamedType|ReflectionUnionType $type,
        Embedded $embedded,
        string $path,
        string $outerPrefix,
        array $within,
    ): array {
        $name = $property->getName();
        $typeName = self::embeddableClass($class, $property, $type, $within);
        $reflection = new ReflectionClass($typeName);
        $prefix = $outerPrefix . ($embedded->prefix ?? self::snakeCase($name) . '_');
        $containers = [['name' => $path, 'class' => $typeName, 'nullable' => $type->allowsNull()]];
        $leaves = [];

        foreach ($reflection->getProperties() as $leaf) {
            if ($leaf->isStatic()) {
                continue;
            }

            $leafName = $leaf->getName();
            $carried = array_find_key(
                [...self::MAPPING_ATTRIBUTES, 'Transient' => Transient::class],
                static fn (string $attribute): bool => !in_array($attribute, [Column::class, Embedded::class], true)
                    && $leaf->getAttributes($attribute) !== [],
            );

            if ($carried !== null) {
                throw MappingException::embeddable($typeName, $leafName, "it carries #[{$carried}]");
            }

            $leafType = self::type($typeName, $leaf);
            $leafPath = "{$path}.{$leafName}";
            $nested = ($leaf->getAttributes(Embedded::class)[0] ?? null)?->newInstance();

            if ($nested !== null) {
                [$inner, $innerLeaves] = self::embedded($entity, $typeName, $leaf, $leafType, $nested, $leafPath, $prefix, [...$within, $typeName]);
                array_push($containers, ...$inner);
                array_push($leaves, ...$innerLeaves);

                continue;
            }

            $mapping = self::property($typeName, $leaf, $leafType);
            $column = $prefix . $mapping['column'];

            if (preg_match('/^' . self::IDENTIFIER . '$/D', $column) !== 1) {
                throw MappingException::invalidColumn($entity, $leafPath, $column);
            }

            $leaves[] = array_replace($mapping, ['name' => $leafPath, 'column' => $column, 'embedded' => $path]);
        }

        if ($leaves === []) {
            throw MappingException::embedded($class, $name, "{$typeName} declares no non-static property to map");
        }

        return [$containers, $leaves];
    }

    /**
     * The final #[Embeddable] class an #[Embedded] property declares, as
     * its type names it, refused when the property carries another
     * attribute of this package or the class already encloses it.
     *
     * @param list<class-string> $within the enclosing #[Embeddable] classes, outermost first
     * @return class-string
     */
    private static function embeddableClass(
        string $class,
        ReflectionProperty $property,
        ReflectionNamedType|ReflectionUnionType $type,
        array $within,
    ): string {
        $typeName = $type instanceof ReflectionNamedType && !$type->isBuiltin() ? $type->getName() : null;
        $reflection = $typeName !== null && class_exists($typeName) ? new ReflectionClass($typeName) : null;
        $carried = array_find_key(
            self::MAPPING_ATTRIBUTES,
            static fn (string $attribute): bool => $attribute !== Embedded::class && $property->getAttributes($attribute) !== [],
        );
        $reason = match (true) {
            $carried === 'Column' => 'it also carries #[Column], and the #[Embeddable] properties name their own columns and converters',
            $carried !== null => "it also carries #[{$carried}]",
            $typeName === null || $reflection === null => "it declares {$type}, and #[Embedded] needs one #[Embeddable] class",
            $reflection->getAttributes(Embeddable::class) === [] => "{$typeName} has no #[Embeddable] attribute",
            !$reflection->isFinal() => "{$typeName} is not final",
            in_array($typeName, $within, true) => "it declares {$typeName}, which already encloses it, and an #[Embeddable] class "
                . 'cannot contain itself: ' . implode(' -> ', [...$within, $typeName]),
            default => null,
        };

        if ($reason !== null) {
            throw MappingException::embedded($class, $property->getName(), $reason);
        }

        /** @var class-string $typeName */
        return $typeName;
    }

    /** Whether $type names one #[Embeddable] class, nullable or not. */
    private static function isEmbeddable(ReflectionNamedType|ReflectionUnionType $type): bool
    {
        return $type instanceof ReflectionNamedType
            && !$type->isBuiltin()
            && class_exists($type->getName())
            && new ReflectionClass($type->getName())->getAttributes(Embeddable::class) !== [];
    }

    /**
     * Whether $property carries #[Transient], refused when it also carries
     * another attribute of this package or declares no default: hydration
     * skips the constructor, so the default is its only initial value.
     */
    private static function transient(string $class, ReflectionProperty $property): bool
    {
        if ($property->getAttributes(Transient::class) === []) {
            return false;
        }

        $name = $property->getName();

        foreach (self::MAPPING_ATTRIBUTES as $short => $attribute) {
            if ($property->getAttributes($attribute) !== []) {
                throw MappingException::transient($class, $name, "it also carries #[{$short}]");
            }
        }

        if (!$property->hasDefaultValue()) {
            throw MappingException::transient(
                $class,
                $name,
                'it declares no default value, and a loaded entity is built without its constructor',
            );
        }

        return true;
    }

    /**
     * The refusals every mapped property shares, column or relationship:
     * each non-static property without #[Transient]. The one composite type
     * returned is array|stdClass, nullable or not, on a property no
     * relationship attribute marks.
     */
    private static function type(string $class, ReflectionProperty $property): ReflectionNamedType|ReflectionUnionType
    {
        $name = $property->getName();
        $type = $property->getType();

        // A relationship is assigned when it is eagerly loaded, after
        // hydration has written the columns.
        if ($property->isReadOnly() && array_any(self::RELATIONSHIPS, static fn (string $attribute): bool => $property->getAttributes($attribute) !== [])) {
            throw MappingException::unsupportedProperty($class, $name, 'is a readonly relationship, and a relationship is assigned when it is loaded');
        }

        // Writing a hooked property through reflection runs its set hook,
        // application code this mapper never invokes.
        if ($property->hasHooks()) {
            throw MappingException::unsupportedProperty($class, $name, 'declares property hooks');
        }

        if ($type === null) {
            throw MappingException::unsupportedProperty($class, $name, 'has no type');
        }

        // `?T` and `T|null` both reflect as a named type; every other
        // union, and every intersection, does not.
        if ($type instanceof ReflectionNamedType || ($type instanceof ReflectionUnionType && self::objectOrList($property, $type))) {
            return $type;
        }

        throw MappingException::unsupportedProperty($class, $name, "declares the composite type {$type}");
    }

    /** Whether $type is array|stdClass, nullable or not, on a property no relationship attribute marks. */
    private static function objectOrList(ReflectionProperty $property, ReflectionUnionType $type): bool
    {
        foreach (self::RELATIONSHIPS as $attribute) {
            if ($property->getAttributes($attribute) !== []) {
                return false;
            }
        }

        $names = array_diff(array_map(strval(...), $type->getTypes()), ['null']);
        sort($names, SORT_STRING);

        return $names === ['array', stdClass::class];
    }

    /**
     * @return PropertyMapping
     */
    private static function property(string $class, ReflectionProperty $property, ReflectionNamedType|ReflectionUnionType $type): array
    {
        $name = $property->getName();
        $relationship = ($property->getAttributes(BelongsTo::class)[0] ?? null)?->newInstance();

        // type() admits a union only on a property without #[BelongsTo].
        if ($relationship !== null && $type instanceof ReflectionNamedType) {
            return self::relationship($class, $property, $type, $relationship);
        }

        $attribute = ($property->getAttributes(Column::class)[0] ?? null)?->newInstance();
        $column = $attribute->name ?? self::snakeCase($name);

        if (preg_match('/^' . self::IDENTIFIER . '$/D', $column) !== 1) {
            throw MappingException::invalidColumn($class, $name, $column);
        }

        if ($attribute?->converter !== null) {
            $converter = self::converter($class, $name, $type, $attribute->converter);

            return ['name' => $name, 'column' => $column, 'type' => 'converted', 'nullable' => $type->allowsNull(), 'enum' => null, 'target' => null, 'converter' => $converter, 'embedded' => null];
        }

        [$scalar, $enum] = self::columnType($class, $name, $type);

        return ['name' => $name, 'column' => $column, 'type' => $scalar, 'nullable' => $type->allowsNull(), 'enum' => $enum, 'target' => null, 'converter' => null, 'embedded' => null];
    }

    /**
     * The column type of a property without a converter, and the backed
     * enum class it holds, if any.
     *
     * @return array{'string'|'int'|'float'|'bool'|'timestamp'|'date'|'json'|'jsonObject'|'jsonObjectOrList', class-string<BackedEnum>|null}
     */
    private static function columnType(string $class, string $name, ReflectionNamedType|ReflectionUnionType $type): array
    {
        $typeName = $type instanceof ReflectionNamedType ? $type->getName() : null;

        if ($typeName === null) {
            $scalar = 'jsonObjectOrList';
        } elseif (in_array($typeName, self::SCALAR_TYPES, true)) {
            $scalar = $typeName;
        } elseif ($typeName === DateTimeImmutable::class) {
            $scalar = 'timestamp';
        } elseif ($typeName === Date::class) {
            $scalar = 'date';
        } elseif ($typeName === 'array') {
            $scalar = 'json';
        } elseif ($typeName === stdClass::class) {
            $scalar = 'jsonObject';
        } elseif (!$type->isBuiltin() && is_subclass_of($typeName, BackedEnum::class)) {
            return [new ReflectionEnum($typeName)->getBackingType()?->getName() === 'int' ? 'int' : 'string', $typeName];
        } elseif (self::isEmbeddable($type)) {
            throw MappingException::unsupportedProperty($class, $name, "declares the #[Embeddable] class {$typeName} without #[Embedded]");
        } else {
            throw MappingException::unsupportedProperty(
                $class,
                $name,
                "declares {$typeName}, which is not string, int, float, bool, array, stdClass, DateTimeImmutable, " . Date::class
                    . ', a backed enum or a class with a #[Column] converter',
            );
        }

        /** @var 'string'|'int'|'float'|'bool'|'timestamp'|'date'|'json'|'jsonObject'|'jsonObjectOrList' $scalar */
        return [$scalar, null];
    }

    /**
     * The converter class #[Column] names, admitted only on a property typed
     * with one class the built-in types leave unmapped, and only when the
     * ORM can build it: a final Converter with no required constructor
     * parameter.
     *
     * @return class-string<Converter<object>>
     */
    private static function converter(string $class, string $name, ReflectionNamedType|ReflectionUnionType $type, string $converter): string
    {
        $typeName = $type instanceof ReflectionNamedType && !$type->isBuiltin() ? $type->getName() : null;
        $reflection = class_exists($converter) ? new ReflectionClass($converter) : null;
        $constructor = $reflection?->getConstructor();
        $reason = match (true) {
            $typeName === null => "it declares {$type}, and a converter maps one class",
            in_array($typeName, [DateTimeImmutable::class, Date::class, stdClass::class], true), is_subclass_of($typeName, BackedEnum::class)
                => "it declares {$typeName}, which the ORM maps itself",
            $reflection === null => "{$converter} is not an existing class",
            !$reflection->implementsInterface(Converter::class) => "{$converter} does not implement " . Converter::class,
            !$reflection->isFinal() => "{$converter} is not final",
            !$reflection->isInstantiable() || ($constructor !== null && $constructor->getNumberOfRequiredParameters() > 0)
                => "{$converter} cannot be built without arguments",
            default => null,
        };

        if ($reason !== null) {
            throw MappingException::converter($class, $name, $reason);
        }

        /** @var class-string<Converter<object>> $converter */
        return $converter;
    }

    /**
     * An unloaded relationship is an uninitialized property, so it has no
     * default value. Its type is resolved by fromClasses() once the target
     * is mapped.
     *
     * @return PropertyMapping
     */
    private static function relationship(
        string $class,
        ReflectionProperty $property,
        ReflectionNamedType $type,
        BelongsTo $relationship,
    ): array {
        $name = $property->getName();
        $reason = match (true) {
            $type->isBuiltin() => "it declares {$type->getName()}, which is not an entity class",
            $property->getAttributes(Column::class) !== [] => 'it also carries #[Column]; name its foreign-key column with #[BelongsTo(column: ...)]',
            $property->getAttributes(Id::class) !== [] => self::CARRIES_ID,
            $property->getAttributes(Version::class) !== [] => self::CARRIES_VERSION,
            $property->hasDefaultValue() => 'it declares a default value, and an unloaded relationship is uninitialized',
            default => null,
        };

        if ($reason !== null) {
            throw MappingException::relationship($class, $name, $reason);
        }

        $column = $relationship->column ?? self::snakeCase($name) . '_id';

        if (preg_match('/^' . self::IDENTIFIER . '$/D', $column) !== 1) {
            throw MappingException::invalidColumn($class, $name, $column);
        }

        /** @var class-string $target */
        $target = $type->getName() === 'self' ? $class : $type->getName();

        return ['name' => $name, 'column' => $column, 'type' => 'int', 'nullable' => $type->allowsNull(), 'enum' => null, 'target' => $target, 'converter' => null, 'embedded' => null];
    }

    /**
     * An unloaded join collection is an uninitialized property, so it has no
     * default value. An owning side carries its join table and columns; an
     * inverse side carries none, and fromClasses() fills them in from the
     * owning property once the target is mapped.
     *
     * @return JoinMapping|null null for a property carrying no #[ManyToMany]
     */
    private static function join(string $class, ReflectionProperty $property, ReflectionNamedType $type): ?array
    {
        $mapping = ($property->getAttributes(ManyToMany::class)[0] ?? null)?->newInstance();

        if ($mapping === null) {
            return null;
        }

        $name = $property->getName();
        $owning = $mapping->mappedBy === null;
        $reason = match (true) {
            $property->getAttributes(BelongsTo::class) !== [] => 'it also carries #[BelongsTo]',
            $property->getAttributes(HasOne::class) !== [] => 'it also carries #[HasOne]',
            $property->getAttributes(HasMany::class) !== [] => 'it also carries #[HasMany]',
            $property->getAttributes(Column::class) !== [] => 'it also carries #[Column]',
            $property->getAttributes(Id::class) !== [] => self::CARRIES_ID,
            $property->getAttributes(Version::class) !== [] => self::CARRIES_VERSION,
            $type->getName() !== 'array' || $type->allowsNull() => "#[ManyToMany] needs the type array, and it declares {$type}",
            $property->hasDefaultValue() => 'it declares a default value, and an unloaded join collection is uninitialized',
            $owning && ($mapping->table === null || $mapping->joinColumn === null || $mapping->inverseJoinColumn === null)
                => 'an owning side names table, joinColumn and inverseJoinColumn',
            !$owning && ($mapping->table !== null || $mapping->joinColumn !== null || $mapping->inverseJoinColumn !== null)
                => 'an inverse side names mappedBy alone, and the owning property names the table and both join columns',
            default => null,
        };

        if ($reason !== null) {
            throw MappingException::join($class, $name, $reason);
        }

        /** @var class-string $target */
        $target = $mapping->target;

        if (!$owning) {
            /** @var string $mappedBy */
            $mappedBy = $mapping->mappedBy;

            return [
                'name' => $name,
                'target' => $target,
                'table' => '',
                'joinColumn' => '',
                'inverseJoinColumn' => '',
                'mappedBy' => $mappedBy,
            ];
        }

        /**
         * @var string $table
         * @var string $joinColumn
         * @var string $inverseJoinColumn
         */
        [$table, $joinColumn, $inverseJoinColumn] = [$mapping->table, $mapping->joinColumn, $mapping->inverseJoinColumn];
        $invalid = match (true) {
            preg_match('/^' . self::IDENTIFIER . '(\.' . self::IDENTIFIER . ')*$/D', $table) !== 1
                => "the join table \"{$table}\" is not one or more identifiers separated by dots",
            preg_match('/^' . self::IDENTIFIER . '$/D', $joinColumn) !== 1
                => "the join column \"{$joinColumn}\" is not an identifier",
            preg_match('/^' . self::IDENTIFIER . '$/D', $inverseJoinColumn) !== 1
                => "the inverse join column \"{$inverseJoinColumn}\" is not an identifier",
            $joinColumn === $inverseJoinColumn
                => "joinColumn and inverseJoinColumn both name \"{$joinColumn}\", and a join row needs a column for each end",
            default => null,
        };

        if ($invalid !== null) {
            throw MappingException::join($class, $name, $invalid);
        }

        return [
            'name' => $name,
            'target' => $target,
            'table' => $table,
            'joinColumn' => $joinColumn,
            'inverseJoinColumn' => $inverseJoinColumn,
            'mappedBy' => null,
        ];
    }

    /**
     * An unloaded inverse relationship is an uninitialized property, so it
     * has no default value: an initialized one is never loaded. Its mappedBy
     * property is resolved by fromClasses() once the target is mapped.
     *
     * @return InverseMapping|null null for a property carrying neither #[HasOne] nor #[HasMany]
     */
    private static function inverse(string $class, ReflectionProperty $property, ReflectionNamedType $type): ?array
    {
        $hasOne = ($property->getAttributes(HasOne::class)[0] ?? null)?->newInstance();
        $hasMany = ($property->getAttributes(HasMany::class)[0] ?? null)?->newInstance();

        if ($hasOne === null && $hasMany === null) {
            return null;
        }

        $name = $property->getName();
        $reason = match (true) {
            $hasOne !== null && $hasMany !== null => 'it carries both #[HasOne] and #[HasMany]',
            $property->getAttributes(BelongsTo::class) !== [] => 'it also carries #[BelongsTo]',
            $property->getAttributes(Column::class) !== [] => 'it also carries #[Column]',
            $property->getAttributes(Id::class) !== [] => self::CARRIES_ID,
            $property->getAttributes(Version::class) !== [] => self::CARRIES_VERSION,
            $hasMany === null && $type->isBuiltin() => "#[HasOne] needs a type naming one entity class, and it declares {$type}",
            $hasMany !== null && ($type->getName() !== 'array' || $type->allowsNull()) => "#[HasMany] needs the type array, and it declares {$type}",
            $property->hasDefaultValue() => 'it declares a default value, and an unloaded inverse relationship is uninitialized',
            default => null,
        };

        if ($reason !== null) {
            throw MappingException::inverse($class, $name, $reason);
        }

        if ($hasMany !== null) {
            return [
                'name' => $name,
                'kind' => 'hasMany',
                'target' => $hasMany->target,
                'mappedBy' => $hasMany->mappedBy,
                'nullable' => false,
                'owned' => $hasMany->owned,
            ];
        }

        /**
         * @var HasOne $hasOne the property carries exactly one of the two
         * @var class-string $target
         */
        $target = $type->getName() === 'self' ? $class : $type->getName();

        return [
            'name' => $name,
            'kind' => 'hasOne',
            'target' => $target,
            'mappedBy' => $hasOne->mappedBy,
            'nullable' => $type->allowsNull(),
            'owned' => $hasOne->owned,
        ];
    }

    /**
     * `ArticleCategory` to `article_category`, `publishedAt` to
     * `published_at`, `HTMLPage` to `html_page`. No pluralization.
     */
    private static function snakeCase(string $name): string
    {
        return strtolower((string) preg_replace(['/([A-Z]+)([A-Z][a-z])/', '/([a-z\d])([A-Z])/'], '$1_$2', $name));
    }
}
