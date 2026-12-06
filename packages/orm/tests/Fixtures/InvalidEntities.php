<?php

declare(strict_types=1);

/**
 * Entity declarations MetadataRegistry must refuse, one per class. Loaded
 * with require_once by MetadataRegistryTest rather than autoloaded, since
 * PSR-4 maps one class per file.
 */

namespace Kinetis\Orm\Tests\Fixtures\Invalid;

use Countable;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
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
use Kinetis\Orm\Tests\Fixtures\ArticleCategory;
use Kinetis\Orm\Tests\Fixtures\ArticleStatus;
use Kinetis\Orm\Tests\Fixtures\Document;
use Kinetis\Orm\Tests\Fixtures\Email;
use Kinetis\Orm\Tests\Fixtures\EmailConverter;
use Kinetis\Orm\Tests\Fixtures\Money;
use Kinetis\Orm\Tests\Fixtures\Priority;
use stdClass;
use Traversable;

final class NotMarked
{
    public int $id;
}

#[Entity]
abstract class AbstractEntity
{
    public int $id;
}

#[Entity]
enum EnumEntity: string
{
    case One = 'one';
}

#[Entity]
final readonly class ReadonlyGeneratedEntity
{
    #[Id(generated: true)]
    public ?int $id;
}

#[Entity]
final readonly class ReadonlyVersionedEntity
{
    public int $id;

    #[Version]
    public int $version;
}

#[Entity]
final readonly class ReadonlyRelatedEntity
{
    public int $id;

    #[BelongsTo]
    public ArticleCategory $category;
}

class ParentRecord
{
}

#[Entity]
final class ChildEntity extends ParentRecord
{
    public int $id;
}

#[Entity]
final class ReadonlyGeneratedIdentifier
{
    #[Id(generated: true)]
    public readonly ?int $id;
}

#[Entity]
final class ReadonlyVersion
{
    public int $id;

    #[Version]
    public readonly int $version;
}

#[Entity]
final class ReadonlyBelongsTo
{
    public int $id;

    #[BelongsTo]
    public readonly ArticleCategory $category;
}

#[Entity]
final class ReadonlyJoin
{
    public int $id;

    /** @var list<ArticleCategory> */
    #[ManyToMany(target: ArticleCategory::class, table: 'j', joinColumn: 'a_id', inverseJoinColumn: 'b_id')]
    public readonly array $categories;
}

#[Entity]
final class HookedProperty
{
    public int $id;

    public string $name {
        set {
            $this->name = strtoupper($value);
        }
    }
}

#[Entity]
final class VirtualProperty
{
    public int $id;

    public string $label {
        get => 'virtual';
    }
}

#[Entity]
final class UntypedProperty
{
    public int $id;

    /** @var mixed */
    public $name;
}

#[Entity]
final class UnionProperty
{
    public int $id;

    public int|string $code;
}

#[Entity]
final class IntersectionProperty
{
    public int $id;

    /** @var Countable&Traversable<int, int> */
    public Countable&Traversable $items;
}

#[Entity]
final class ArrayIdentifier
{
    /** @var array<array-key, mixed> */
    public array $id;
}

#[Entity]
final class ArrayVersion
{
    public int $id;

    /** @var array<array-key, mixed> */
    #[Version]
    public array $version;
}

#[Entity]
final class ArrayRelationship
{
    public int $id;

    /** @var array<array-key, mixed> */
    #[BelongsTo]
    public array $tags;
}

#[Entity]
final class MutableDateProperty
{
    public int $id;

    public DateTime $publishedAt;
}

#[Entity]
final class DateInterfaceProperty
{
    public int $id;

    public DateTimeInterface $publishedAt;
}

final class LocalDate extends DateTimeImmutable
{
}

#[Entity]
final class DateSubclassProperty
{
    public int $id;

    public ?LocalDate $publishedAt;
}

#[Entity]
final class TimestampIdentifier
{
    public DateTimeImmutable $id;
}

#[Entity]
final class TimestampVersion
{
    public int $id;

    #[Version]
    public DateTimeImmutable $version;
}

#[Entity]
final class TimestampRelationship
{
    public int $id;

    #[BelongsTo]
    public DateTimeImmutable $publishedAt;
}

/** Shares its short name with Kinetis\Orm\Date and nothing else. */
final class Date
{
}

#[Entity]
final class LookalikeDateProperty
{
    public int $id;

    public Date $bookedOn;
}

#[Entity]
final class DateIdentifier
{
    public \Kinetis\Orm\Date $id;
}

#[Entity]
final class DateVersion
{
    public int $id;

    #[Version]
    public \Kinetis\Orm\Date $version;
}

#[Entity]
final class MixedProperty
{
    public int $id;

    public mixed $data;
}

#[Entity]
final class ObjectProperty
{
    public int $id;

    public object $data;
}

#[Entity]
final class WideJsonUnion
{
    public int $id;

    /** @var array<array-key, mixed>|stdClass|int */
    public array|stdClass|int $data;
}

#[Entity]
final class JsonUnionIdentifier
{
    /** @var list<mixed>|stdClass */
    public array|stdClass $id;
}

#[Entity]
final class StdClassVersion
{
    public int $id;

    #[Version]
    public stdClass $version;
}

#[Entity]
final class JsonUnionHasMany
{
    public int $id;

    /** @var list<self>|stdClass */
    #[HasMany(target: self::class, mappedBy: 'parent')]
    public array|stdClass $children;
}

#[Entity]
final class JsonUnionManyToMany
{
    public int $id;

    /** @var list<ArticleCategory>|stdClass */
    #[ManyToMany(target: ArticleCategory::class, table: 'j', joinColumn: 'a_id', inverseJoinColumn: 'b_id')]
    public array|stdClass $categories;
}

#[Entity]
final class StdClassRelationship
{
    public int $id;

    #[BelongsTo]
    public stdClass $parent;
}

enum Suit
{
    case Hearts;
}

#[Entity]
final class UnitEnumProperty
{
    public int $id;

    public Suit $suit;
}

#[Entity]
final class MissingIdentifier
{
    public string $name;
}

#[Entity]
final class TwoIdentifiers
{
    #[Id]
    public int $first;

    #[Id]
    public int $second;
}

#[Entity]
final class FloatIdentifier
{
    public float $id;
}

#[Entity]
final class EnumIdentifier
{
    public ArticleStatus $id;
}

#[Entity]
final class GeneratedStringIdentifier
{
    #[Id(generated: true)]
    public ?string $id;
}

#[Entity]
final class GeneratedNonNullableIdentifier
{
    #[Id(generated: true)]
    public int $id;
}

#[Entity]
final class NullableVersion
{
    public int $id;

    #[Version]
    public ?int $version;
}

#[Entity]
final class StringVersion
{
    public int $id;

    #[Version]
    public string $version;
}

#[Entity]
final class EnumVersion
{
    public int $id;

    #[Version]
    public Priority $version;
}

#[Entity]
final class TwoVersions
{
    public int $id;

    #[Version]
    public int $first;

    #[Version]
    public int $second;
}

#[Entity]
final class IdentifierVersion
{
    #[Id]
    #[Version]
    public int $id;
}

#[Entity(table: 'article-list')]
final class InvalidTable
{
    public int $id;
}

#[Entity(table: '')]
final class EmptyTable
{
    public int $id;
}

#[Entity(table: 'reporting.')]
final class TrailingDotTable
{
    public int $id;
}

#[Entity]
final class InvalidColumn
{
    public int $id;

    #[Column(name: 'first name')]
    public string $name;
}

#[Entity]
final class EmptyColumn
{
    public int $id;

    #[Column(name: '')]
    public string $name;
}

#[Entity]
final class DuplicateColumn
{
    public int $id;

    #[Column(name: 'ID')]
    public int $legacyId;
}

#[Entity]
final class RelationshipScalar
{
    public int $id;

    #[BelongsTo]
    public int $categoryId;
}

#[Entity]
final class RelationshipWithColumn
{
    public int $id;

    #[BelongsTo]
    #[Column(name: 'category')]
    public ArticleCategory $category;
}

#[Entity]
final class RelationshipIdentifier
{
    public int $id;

    #[Id]
    #[BelongsTo]
    public ArticleCategory $category;
}

#[Entity]
final class RelationshipVersion
{
    public int $id;

    #[Version]
    #[BelongsTo]
    public ArticleCategory $category;
}

#[Entity]
final class RelationshipDefault
{
    public int $id;

    #[BelongsTo]
    public ?ArticleCategory $category = null;
}

#[Entity]
final class RelationshipInvalidColumn
{
    public int $id;

    #[BelongsTo(column: 'category id')]
    public ArticleCategory $category;
}

#[Entity]
final class RelationshipDuplicateColumn
{
    public int $id;

    public int $categoryId;

    #[BelongsTo]
    public ArticleCategory $category;
}

#[Entity]
final class RelationshipUnknownTarget
{
    public int $id;

    #[BelongsTo]
    public Document $document;
}

#[Entity]
final class RelationshipIdentifierByName
{
    #[BelongsTo]
    public ArticleCategory $id;
}

#[Entity]
final class InverseDefaultList
{
    public int $id;

    /** @var list<self> */
    #[HasMany(target: self::class, mappedBy: 'parent')]
    public array $children = [];
}

#[Entity]
final class InverseDefaultNull
{
    public int $id;

    #[HasOne(mappedBy: 'parent')]
    public ?self $child = null;
}

#[Entity]
final class HasOneScalar
{
    public int $id;

    #[HasOne(mappedBy: 'parent')]
    public ?int $childId;
}

#[Entity]
final class HasOneArray
{
    public int $id;

    /** @var list<self> */
    #[HasOne(mappedBy: 'parent')]
    public array $children;
}

#[Entity]
final class HasManyNullable
{
    public int $id;

    /** @var list<self>|null */
    #[HasMany(target: self::class, mappedBy: 'parent')]
    public ?array $children;
}

#[Entity]
final class HasManyObject
{
    public int $id;

    #[HasMany(target: ArticleCategory::class, mappedBy: 'parent')]
    public ArticleCategory $category;
}

#[Entity]
final class InverseBoth
{
    public int $id;

    #[HasOne(mappedBy: 'parent')]
    #[HasMany(target: self::class, mappedBy: 'parent')]
    public ?self $child;
}

#[Entity]
final class InverseBelongsTo
{
    public int $id;

    #[BelongsTo]
    #[HasOne(mappedBy: 'parent')]
    public ?self $child;
}

#[Entity]
final class InverseWithColumn
{
    public int $id;

    /** @var list<self> */
    #[HasMany(target: self::class, mappedBy: 'parent')]
    #[Column(name: 'children')]
    public array $children;
}

#[Entity]
final class InverseIdentifier
{
    #[Id]
    #[HasOne(mappedBy: 'parent')]
    public ?self $twin;
}

#[Entity]
final class InverseVersion
{
    public int $id;

    /** @var list<self> */
    #[Version]
    #[HasMany(target: self::class, mappedBy: 'parent')]
    public array $children;
}

#[Entity]
final class InverseReadonly
{
    public int $id;

    /** @var list<self> */
    #[HasMany(target: self::class, mappedBy: 'parent')]
    public readonly array $children;
}

#[Entity]
final class HasManyUnknownTarget
{
    public int $id;

    /** @var list<Document> */
    #[HasMany(target: Document::class, mappedBy: 'owner')]
    public array $documents;
}

#[Entity]
final class HasOneUnknownTarget
{
    public int $id;

    #[HasOne(mappedBy: 'owner')]
    public ?Document $document;
}

#[Entity]
final class InverseUnknownMappedBy
{
    public int $id;

    /** @var list<self> */
    #[HasMany(target: self::class, mappedBy: 'parent')]
    public array $children;
}

#[Entity]
final class InverseMappedByInverse
{
    public int $id;

    /** @var list<self> */
    #[HasMany(target: self::class, mappedBy: 'children')]
    public array $children;
}

#[Entity]
final class InverseScalarMappedBy
{
    public int $id;

    public ?int $parent;

    /** @var list<self> */
    #[HasMany(target: self::class, mappedBy: 'parent')]
    public array $children;
}

#[Entity]
final class InverseChild
{
    public int $id;

    #[BelongsTo]
    public ArticleCategory $category;
}

#[Entity]
final class InverseWrongDirection
{
    public int $id;

    /** @var list<InverseChild> */
    #[HasMany(target: InverseChild::class, mappedBy: 'category')]
    public array $children;
}

#[Entity]
final class InverseWrongSelf
{
    public int $id;

    #[BelongsTo]
    public ArticleCategory $category;

    #[HasOne(mappedBy: 'category')]
    public ?self $twin;
}

#[Entity]
final class OwnedChild
{
    public int $id;

    #[BelongsTo]
    public OwnedFirst $first;

    #[BelongsTo]
    public OwnedSecond $second;
}

#[Entity]
final class OwnedFirst
{
    public int $id;

    /** @var list<OwnedChild> */
    #[HasMany(target: OwnedChild::class, mappedBy: 'first', owned: true)]
    public array $children;
}

#[Entity]
final class OwnedSecond
{
    public int $id;

    /** @var list<OwnedChild> */
    #[HasMany(target: OwnedChild::class, mappedBy: 'second', owned: true)]
    public array $children;
}

#[Entity]
final class OwnedTwice
{
    public int $id;

    /** @var list<OwnedOnce> */
    #[HasMany(target: OwnedOnce::class, mappedBy: 'owner', owned: true)]
    public array $children;

    #[HasOne(mappedBy: 'owner', owned: true)]
    public ?OwnedOnce $first;
}

#[Entity]
final class OwnedOnce
{
    public int $id;

    #[BelongsTo]
    public OwnedTwice $owner;
}

#[Entity]
final class JoinDefault
{
    public int $id;

    /** @var list<ArticleCategory> */
    #[ManyToMany(target: ArticleCategory::class, table: 'j', joinColumn: 'a_id', inverseJoinColumn: 'b_id')]
    public array $categories = [];
}

#[Entity]
final class JoinNullable
{
    public int $id;

    /** @var list<ArticleCategory>|null */
    #[ManyToMany(target: ArticleCategory::class, table: 'j', joinColumn: 'a_id', inverseJoinColumn: 'b_id')]
    public ?array $categories;
}

#[Entity]
final class JoinObject
{
    public int $id;

    #[ManyToMany(target: ArticleCategory::class, table: 'j', joinColumn: 'a_id', inverseJoinColumn: 'b_id')]
    public ArticleCategory $category;
}

#[Entity]
final class JoinWithHasMany
{
    public int $id;

    /** @var list<ArticleCategory> */
    #[ManyToMany(target: ArticleCategory::class, table: 'j', joinColumn: 'a_id', inverseJoinColumn: 'b_id')]
    #[HasMany(target: ArticleCategory::class, mappedBy: 'id')]
    public array $categories;
}

#[Entity]
final class JoinWithColumn
{
    public int $id;

    /** @var list<ArticleCategory> */
    #[ManyToMany(target: ArticleCategory::class, table: 'j', joinColumn: 'a_id', inverseJoinColumn: 'b_id')]
    #[Column(name: 'categories')]
    public array $categories;
}

#[Entity]
final class JoinWithoutTable
{
    public int $id;

    /** @var list<ArticleCategory> */
    #[ManyToMany(target: ArticleCategory::class, joinColumn: 'a_id', inverseJoinColumn: 'b_id')]
    public array $categories;
}

#[Entity]
final class JoinInverseWithTable
{
    public int $id;

    /** @var list<ArticleCategory> */
    #[ManyToMany(target: ArticleCategory::class, table: 'j', mappedBy: 'others')]
    public array $categories;
}

#[Entity]
final class JoinInvalidTable
{
    public int $id;

    /** @var list<ArticleCategory> */
    #[ManyToMany(target: ArticleCategory::class, table: 'join-table', joinColumn: 'a_id', inverseJoinColumn: 'b_id')]
    public array $categories;
}

#[Entity]
final class JoinInvalidColumn
{
    public int $id;

    /** @var list<ArticleCategory> */
    #[ManyToMany(target: ArticleCategory::class, table: 'j', joinColumn: 'a id', inverseJoinColumn: 'b_id')]
    public array $categories;
}

#[Entity]
final class JoinOneColumn
{
    public int $id;

    /** @var list<self> */
    #[ManyToMany(target: self::class, table: 'j', joinColumn: 'peer_id', inverseJoinColumn: 'peer_id')]
    public array $peers;
}

#[Entity]
final class JoinUnknownTarget
{
    public int $id;

    /** @var list<Document> */
    #[ManyToMany(target: Document::class, table: 'j', joinColumn: 'a_id', inverseJoinColumn: 'b_id')]
    public array $documents;
}

#[Entity]
final class JoinUnknownMappedBy
{
    public int $id;

    /** @var list<self> */
    #[ManyToMany(target: self::class, mappedBy: 'peers')]
    public array $mirrors;
}

#[Entity]
final class JoinMappedByInverse
{
    public int $id;

    /** @var list<self> */
    #[ManyToMany(target: self::class, table: 'j', joinColumn: 'a_id', inverseJoinColumn: 'b_id')]
    public array $peers;

    /** @var list<self> */
    #[ManyToMany(target: self::class, mappedBy: 'mirrors')]
    public array $mirrors;
}

#[Entity]
final class JoinWrongDirection
{
    public int $id;

    /** @var list<JoinElsewhere> */
    #[ManyToMany(target: JoinElsewhere::class, mappedBy: 'categories')]
    public array $others;
}

#[Entity]
final class JoinElsewhere
{
    public int $id;

    /** @var list<ArticleCategory> */
    #[ManyToMany(target: ArticleCategory::class, table: 'j', joinColumn: 'a_id', inverseJoinColumn: 'b_id')]
    public array $categories;
}

#[Entity(connection: 'Reporting')]
final class UppercaseConnection
{
    public int $id;
}

#[Entity(connection: 'report_ing')]
final class UnderscoreConnection
{
    public int $id;
}

#[Entity(connection: '2nd')]
final class DigitFirstConnection
{
    public int $id;
}

#[Entity(connection: '')]
final class EmptyConnection
{
    public int $id;
}

#[Entity(connection: 'app')]
final class AppConnection
{
    public int $id;
}

#[Entity(connection: 'ledger')]
final class CrossBelongsTo
{
    public int $id;

    #[BelongsTo]
    public ArticleCategory $category;
}

#[Entity(connection: 'ledger')]
final class CrossHasManyOwner
{
    public int $id;

    /** @var list<CrossHasManyTarget> */
    #[HasMany(target: CrossHasManyTarget::class, mappedBy: 'owner')]
    public array $targets;
}

#[Entity]
final class CrossHasManyTarget
{
    public int $id;

    #[BelongsTo]
    public CrossHasManyOwner $owner;
}

#[Entity(connection: 'ledger')]
final class CrossHasOneOwner
{
    public int $id;

    #[HasOne(mappedBy: 'owner')]
    public ?CrossHasOneTarget $target;
}

#[Entity]
final class CrossHasOneTarget
{
    public int $id;

    #[BelongsTo]
    public CrossHasOneOwner $owner;
}

#[Entity(connection: 'ledger')]
final class CrossJoinOwner
{
    public int $id;

    /** @var list<ArticleCategory> */
    #[ManyToMany(target: ArticleCategory::class, table: 'j', joinColumn: 'a_id', inverseJoinColumn: 'b_id')]
    public array $categories;
}

#[Entity(connection: 'ledger')]
final class CrossJoinInverse
{
    public int $id;

    /** @var list<CrossJoinOwning> */
    #[ManyToMany(target: CrossJoinOwning::class, mappedBy: 'inverses')]
    public array $owners;
}

#[Entity]
final class CrossJoinOwning
{
    public int $id;

    /** @var list<CrossJoinInverse> */
    #[ManyToMany(target: CrossJoinInverse::class, table: 'j', joinColumn: 'a_id', inverseJoinColumn: 'b_id')]
    public array $inverses;
}

#[Entity]
final class TransientWithoutDefault
{
    public int $id;

    /** @var list<object> */
    #[Transient]
    public array $pendingEvents;
}

#[Entity]
final class TransientPromoted
{
    public int $id;

    /** @param list<object> $pendingEvents */
    public function __construct(#[Transient] public array $pendingEvents = []) {}
}

#[Entity]
final class TransientIdentifier
{
    #[Id, Transient]
    public int $key = 0;
}

#[Entity]
final class TransientColumn
{
    public int $id;

    #[Column(name: 'note'), Transient]
    public string $note = '';
}

#[Entity]
final class TransientVersion
{
    public int $id;

    #[Version, Transient]
    public int $version = 1;
}

#[Entity]
final class TransientBelongsTo
{
    public int $id;

    #[BelongsTo, Transient]
    public ?ArticleCategory $category = null;
}

#[Entity]
final class TransientHasOne
{
    public int $id;

    #[HasOne(target: Document::class, mappedBy: 'owner'), Transient]
    public ?Document $document = null;
}

#[Entity]
final class TransientHasMany
{
    public int $id;

    /** @var list<Document> */
    #[HasMany(target: Document::class, mappedBy: 'owner'), Transient]
    public array $documents = [];
}

#[Entity]
final class TransientManyToMany
{
    public int $id;

    /** @var list<ArticleCategory> */
    #[ManyToMany(target: ArticleCategory::class, table: 'j', joinColumn: 'a_id', inverseJoinColumn: 'b_id'), Transient]
    public array $categories = [];
}

#[Entity]
final class UnconvertedValueObject
{
    public int $id;

    public Email $email;
}

#[Entity]
final class ConverterOnString
{
    public int $id;

    #[Column(converter: EmailConverter::class)]
    public string $email;
}

#[Entity]
final class ConverterOnTimestamp
{
    public int $id;

    #[Column(converter: EmailConverter::class)]
    public DateTimeImmutable $at;
}

#[Entity]
final class ConverterOnEnum
{
    public int $id;

    #[Column(converter: EmailConverter::class)]
    public ArticleStatus $status;
}

#[Entity]
final class ConverterOnJsonUnion
{
    public int $id;

    /** @var array<string, mixed>|stdClass */
    #[Column(converter: EmailConverter::class)]
    public array|stdClass $data;
}

#[Entity]
final class MissingConverter
{
    public int $id;

    #[Column(converter: 'Kinetis\\Orm\\Tests\\Fixtures\\Invalid\\NoSuchConverter')]
    public Email $email;
}

#[Entity]
final class NotAConverter
{
    public int $id;

    #[Column(converter: ArticleCategory::class)]
    public Email $email;
}

/** @implements Converter<Email> */
class OpenConverter implements Converter
{
    public function toDatabase(object $value): string
    {
        return '';
    }

    public function fromDatabase(int|float|string|bool $value): Email
    {
        return new Email('a@b');
    }
}

#[Entity]
final class NonFinalConverter
{
    public int $id;

    #[Column(converter: OpenConverter::class)]
    public Email $email;
}

/** @implements Converter<Email> */
final class ConfiguredConverter implements Converter
{
    public function __construct(public string $domain) {}

    public function toDatabase(object $value): string
    {
        return '';
    }

    public function fromDatabase(int|float|string|bool $value): Email
    {
        return new Email("a@{$this->domain}");
    }
}

#[Entity]
final class ConverterNeedingArguments
{
    public int $id;

    #[Column(converter: ConfiguredConverter::class)]
    public Email $email;
}

#[Entity]
final class GeneratedConvertedIdentifier
{
    #[Id(generated: true), Column(converter: EmailConverter::class)]
    public ?Email $id = null;
}

#[Entity]
final class ConvertedVersion
{
    public int $id;

    #[Version, Column(converter: EmailConverter::class)]
    public Email $version;
}

interface EntityInterface
{
}

#[Entity]
final class EmbeddedIdentifier
{
    #[Id, Embedded]
    public Money $id;
}

#[Entity]
final class EmbeddedVersion
{
    public int $id;

    #[Version, Embedded]
    public Money $version;
}

#[Entity]
final class EmbeddedWithConverter
{
    public int $id;

    #[Embedded, Column(converter: EmailConverter::class)]
    public Money $price;
}

#[Entity]
final class EmbeddedRelationship
{
    public int $id;

    #[Embedded, BelongsTo]
    public Money $price;
}

#[Entity]
final class EmbeddedRelationshipTarget
{
    public int $id;

    #[BelongsTo]
    public Money $price;
}

#[Entity]
final class EmbeddedCollection
{
    public int $id;

    /** @var list<Money> */
    #[Embedded]
    public array $prices;
}

#[Entity]
final class EmbeddedPlainClass
{
    public int $id;

    #[Embedded]
    public Email $email;
}

#[Embeddable]
class OpenMoney
{
    public int $amount;
}

#[Entity]
final class EmbeddedOpenClass
{
    public int $id;

    #[Embedded]
    public OpenMoney $price;
}

#[Embeddable]
final class EmptyValue
{
    public static int $instances = 0;
}

#[Entity]
final class EmbeddedEmpty
{
    public int $id;

    #[Embedded]
    public EmptyValue $value;
}

#[Entity]
final class EmbeddableWithoutEmbedded
{
    public int $id;

    public Money $price;
}

#[Entity]
final class EmbeddedInvalidPrefix
{
    public int $id;

    #[Embedded(prefix: 'net-')]
    public Money $price;
}

#[Entity]
final class EmbeddedDuplicateColumn
{
    public int $id;

    #[Embedded]
    public Money $price;

    public int $priceAmount;
}

#[Entity]
final class TransientEmbedded
{
    public int $id;

    #[Transient, Embedded]
    public ?Money $price = null;
}

#[Embeddable]
final class LeafRelationship
{
    #[BelongsTo]
    public ArticleCategory $category;
}

#[Embeddable]
final class LeafIdentifier
{
    #[Id]
    public int $code;
}

#[Embeddable]
final class LeafVersion
{
    #[Version]
    public int $revision;
}

#[Embeddable]
final class LeafTransient
{
    public int $amount;

    #[Transient]
    public int $cache = 0;
}

#[Embeddable]
final class LeafHooked
{
    public string $label {
        set {
            $this->label = trim($value);
        }
    }
}

#[Embeddable]
final class LeafNested
{
    public Money $total;
}


#[Entity]
final class HoldsLeafRelationship
{
    public int $id;

    #[Embedded]
    public LeafRelationship $value;
}

#[Entity]
final class HoldsLeafIdentifier
{
    public int $id;

    #[Embedded]
    public LeafIdentifier $value;
}

#[Entity]
final class HoldsLeafVersion
{
    public int $id;

    #[Embedded]
    public LeafVersion $value;
}

#[Entity]
final class HoldsLeafTransient
{
    public int $id;

    #[Embedded]
    public LeafTransient $value;
}

#[Entity]
final class HoldsLeafHooked
{
    public int $id;

    #[Embedded]
    public LeafHooked $value;
}

#[Entity]
final class HoldsLeafNested
{
    public int $id;

    #[Embedded]
    public LeafNested $value;
}

#[Embeddable]
final class SelfEnclosing
{
    public int $amount;

    #[Embedded]
    public ?SelfEnclosing $next = null;
}

#[Entity]
final class HoldsSelfEnclosing
{
    public int $id;

    #[Embedded]
    public SelfEnclosing $value;
}

#[Embeddable]
final class CycleOuter
{
    public int $amount;

    #[Embedded]
    public ?CycleInner $inner = null;
}

#[Embeddable]
final class CycleInner
{
    public int $count;

    #[Embedded]
    public ?CycleOuter $outer = null;
}

#[Entity]
final class HoldsCycle
{
    public int $id;

    #[Embedded]
    public CycleOuter $value;
}

#[Embeddable]
final class NestsLeafIdentifier
{
    #[Embedded]
    public LeafIdentifier $inner;
}

#[Entity]
final class HoldsNestedLeafIdentifier
{
    public int $id;

    #[Embedded]
    public NestsLeafIdentifier $value;
}

#[Embeddable]
final class NestsLeafVersion
{
    #[Embedded]
    public LeafVersion $inner;
}

#[Entity]
final class HoldsNestedLeafVersion
{
    public int $id;

    #[Embedded]
    public NestsLeafVersion $value;
}

#[Embeddable]
final class NestsLeafRelationship
{
    #[Embedded]
    public LeafRelationship $inner;
}

#[Entity]
final class HoldsNestedLeafRelationship
{
    public int $id;

    #[Embedded]
    public NestsLeafRelationship $value;
}

#[Embeddable]
final class NestsLeafTransient
{
    #[Embedded]
    public LeafTransient $inner;
}

#[Entity]
final class HoldsNestedLeafTransient
{
    public int $id;

    #[Embedded]
    public NestsLeafTransient $value;
}

#[Embeddable]
final class NestsLeafHooked
{
    #[Embedded]
    public LeafHooked $inner;
}

#[Entity]
final class HoldsNestedLeafHooked
{
    public int $id;

    #[Embedded]
    public NestsLeafHooked $value;
}

#[Embeddable]
final class NestsWithConverter
{
    #[Embedded, Column(converter: EmailConverter::class)]
    public Money $total;
}

#[Entity]
final class HoldsNestedWithConverter
{
    public int $id;

    #[Embedded]
    public NestsWithConverter $value;
}

#[Embeddable]
final class NestsCollection
{
    /** @var list<Money> */
    #[Embedded]
    public array $totals;
}

#[Entity]
final class HoldsNestedCollection
{
    public int $id;

    #[Embedded]
    public NestsCollection $value;
}

#[Embeddable]
final class NestsMoney
{
    #[Embedded]
    public Money $price;
}

#[Entity]
final class NestedDuplicateColumn
{
    public int $id;

    #[Embedded]
    public NestsMoney $wrap;

    public int $wrapPriceAmount;
}
