<?php

declare(strict_types=1);

namespace Kinetis\McpProtocol;

use InvalidArgumentException;
use stdClass;

/**
 * One form-mode `elicitation/create` request, as revision 2026-07-28
 * carries it inside an {@see InputRequiredResult}: a message for the user
 * and the `requestedSchema` their answer must match.
 *
 * The schema is the restricted subset the revision allows: a flat object
 * whose properties are each a string, number, integer or boolean schema,
 * a single-select enum (`enum`, or `oneOf` of `const`/`title` pairs), or a
 * multi-select enum (an `array` of such strings). Anything else, a nested
 * object, an array of anything but enum strings, or a JSON Schema keyword
 * outside that subset, is refused here, when the server builds the
 * request, rather than handed to a client that cannot render it. A schema
 * with no properties asks only for approval.
 */
final readonly class ElicitationRequest
{
    private const array COMMON = ['type', 'title', 'description'];

    private const array STRING_FORMATS = ['email', 'uri', 'date', 'date-time'];

    /**
     * @param array<string, mixed> $requestedSchema
     * @throws InvalidArgumentException when the schema is outside the
     *     revision's restricted subset
     */
    public function __construct(
        public string $message,
        public array $requestedSchema,
    ) {
        self::checkSchema($requestedSchema);
    }

    /**
     * The `properties` member, each property's schema keyed by its name.
     *
     * @return array<string, array<string, mixed>>
     */
    public function properties(): array
    {
        /** @var array<string, array<string, mixed>> */
        return $this->requestedSchema['properties'];
    }

    /**
     * @return list<string>
     */
    public function required(): array
    {
        /** @var list<string> */
        return $this->requestedSchema['required'] ?? [];
    }

    /**
     * The request as an `inputRequests` value.
     *
     * @return array<string, mixed>
     */
    public function toWire(): array
    {
        $properties = $this->properties();

        return [
            'method' => 'elicitation/create',
            'params' => [
                'mode' => 'form',
                'message' => $this->message,
                'requestedSchema' => [
                    ...$this->requestedSchema,
                    // An empty map is a PHP list, which would encode as
                    // `[]` where the schema requires an object.
                    'properties' => $properties === [] ? new stdClass() : $properties,
                ],
            ],
        ];
    }

    /**
     * @param array<array-key, mixed> $schema
     */
    private static function checkSchema(array $schema): void
    {
        self::onlyKeys($schema, ['$schema', 'type', 'properties', 'required'], 'requestedSchema');

        if (($schema['type'] ?? null) !== 'object') {
            throw new InvalidArgumentException('An elicitation requestedSchema must have "type": "object".');
        }

        if (array_key_exists('$schema', $schema) && !is_string($schema['$schema'])) {
            throw new InvalidArgumentException('An elicitation requestedSchema "$schema" must be a string.');
        }

        $properties = $schema['properties'] ?? null;

        if (!is_array($properties) || ($properties !== [] && array_is_list($properties))) {
            throw new InvalidArgumentException('An elicitation requestedSchema must carry a "properties" map.');
        }

        foreach ($properties as $name => $property) {
            if (!is_string($name) || $name === '' || !is_array($property)) {
                throw new InvalidArgumentException('Each elicitation property must be a schema keyed by a non-empty name.');
            }

            self::checkProperty($name, $property);
        }

        if (array_key_exists('required', $schema)) {
            self::checkRequired($schema['required'], $properties);
        }
    }

    /**
     * @param array<array-key, mixed> $properties
     */
    private static function checkRequired(mixed $required, array $properties): void
    {
        if (!is_array($required) || !array_is_list($required)) {
            throw new InvalidArgumentException('An elicitation requestedSchema "required" must be a list of property names.');
        }

        foreach ($required as $name) {
            if (!is_string($name) || !array_key_exists($name, $properties)) {
                throw new InvalidArgumentException('An elicitation requestedSchema "required" may name only its own properties.');
            }
        }
    }

    /**
     * @param array<array-key, mixed> $property
     */
    private static function checkProperty(string $name, array $property): void
    {
        $type = $property['type'] ?? null;
        $where = "elicitation property \"{$name}\"";

        foreach (['title', 'description'] as $text) {
            if (array_key_exists($text, $property) && !is_string($property[$text])) {
                throw new InvalidArgumentException("The {$where} \"{$text}\" must be a string.");
            }
        }

        match (true) {
            $type === 'string' && array_key_exists('enum', $property) => self::checkEnum($where, $property),
            $type === 'string' && array_key_exists('oneOf', $property) => self::checkTitledEnum($where, $property),
            $type === 'string' => self::checkString($where, $property),
            $type === 'number', $type === 'integer' => self::checkNumber($where, $property),
            $type === 'boolean' => self::checkBoolean($where, $property),
            $type === 'array' => self::checkMultiSelect($where, $property),
            default => throw new InvalidArgumentException(
                "The {$where} must be a string, number, integer, boolean or multi-select enum schema.",
            ),
        };
    }

    /**
     * @param array<array-key, mixed> $property
     */
    private static function checkString(string $where, array $property): void
    {
        self::onlyKeys($property, [...self::COMMON, 'minLength', 'maxLength', 'format', 'default'], $where);
        self::nonNegativeInts($property, ['minLength', 'maxLength'], $where);

        if (array_key_exists('format', $property) && !in_array($property['format'], self::STRING_FORMATS, true)) {
            throw new InvalidArgumentException("The {$where} \"format\" must be one of email, uri, date or date-time.");
        }

        if (array_key_exists('default', $property) && !is_string($property['default'])) {
            throw new InvalidArgumentException("The {$where} \"default\" must be a string.");
        }
    }

    /**
     * @param array<array-key, mixed> $property
     */
    private static function checkEnum(string $where, array $property): void
    {
        self::onlyKeys($property, [...self::COMMON, 'enum', 'enumNames', 'default'], $where);
        self::stringList($property['enum'] ?? null, "{$where} \"enum\"");

        if (array_key_exists('enumNames', $property)) {
            self::stringList($property['enumNames'], "{$where} \"enumNames\"");
        }

        if (array_key_exists('default', $property) && !is_string($property['default'])) {
            throw new InvalidArgumentException("The {$where} \"default\" must be a string.");
        }
    }

    /**
     * @param array<array-key, mixed> $property
     */
    private static function checkTitledEnum(string $where, array $property): void
    {
        self::onlyKeys($property, [...self::COMMON, 'oneOf', 'default'], $where);
        self::options($property['oneOf'] ?? null, "{$where} \"oneOf\"");

        if (array_key_exists('default', $property) && !is_string($property['default'])) {
            throw new InvalidArgumentException("The {$where} \"default\" must be a string.");
        }
    }

    /**
     * @param array<array-key, mixed> $property
     */
    private static function checkNumber(string $where, array $property): void
    {
        self::onlyKeys($property, [...self::COMMON, 'minimum', 'maximum', 'default'], $where);

        foreach (['minimum', 'maximum', 'default'] as $bound) {
            if (array_key_exists($bound, $property) && !is_int($property[$bound]) && !is_float($property[$bound])) {
                throw new InvalidArgumentException("The {$where} \"{$bound}\" must be a number.");
            }
        }
    }

    /**
     * @param array<array-key, mixed> $property
     */
    private static function checkBoolean(string $where, array $property): void
    {
        self::onlyKeys($property, [...self::COMMON, 'default'], $where);

        if (array_key_exists('default', $property) && !is_bool($property['default'])) {
            throw new InvalidArgumentException("The {$where} \"default\" must be a boolean.");
        }
    }

    /**
     * @param array<array-key, mixed> $property
     */
    private static function checkMultiSelect(string $where, array $property): void
    {
        self::onlyKeys($property, [...self::COMMON, 'minItems', 'maxItems', 'items', 'default'], $where);
        self::nonNegativeInts($property, ['minItems', 'maxItems'], $where);

        $items = $property['items'] ?? null;

        if (!is_array($items)) {
            throw new InvalidArgumentException("The {$where} must carry an \"items\" enum.");
        }

        if (array_key_exists('anyOf', $items)) {
            self::onlyKeys($items, ['anyOf'], "{$where} \"items\"");
            self::options($items['anyOf'], "{$where} \"items.anyOf\"");
        } else {
            self::onlyKeys($items, ['type', 'enum'], "{$where} \"items\"");

            if (($items['type'] ?? null) !== 'string') {
                throw new InvalidArgumentException("The {$where} items must be strings: only multi-select enums are arrays.");
            }

            self::stringList($items['enum'] ?? null, "{$where} \"items.enum\"");
        }

        if (array_key_exists('default', $property)) {
            self::stringList($property['default'], "{$where} \"default\"", allowEmpty: true);
        }
    }

    private static function options(mixed $options, string $where): void
    {
        if (!is_array($options) || $options === [] || !array_is_list($options)) {
            throw new InvalidArgumentException("The {$where} must be a non-empty list of options.");
        }

        foreach ($options as $option) {
            if (
                !is_array($option)
                || (array_keys($option) !== ['const', 'title'] && array_keys($option) !== ['title', 'const'])
                || !is_string($option['const'] ?? null)
                || !is_string($option['title'] ?? null)
            ) {
                throw new InvalidArgumentException("Each {$where} option must be a \"const\" and a \"title\" string.");
            }
        }
    }

    private static function stringList(mixed $value, string $where, bool $allowEmpty = false): void
    {
        if (!is_array($value) || (!$allowEmpty && $value === []) || !array_is_list($value)) {
            throw new InvalidArgumentException("The {$where} must be a non-empty list of strings.");
        }

        foreach ($value as $item) {
            if (!is_string($item)) {
                throw new InvalidArgumentException("The {$where} must be a list of strings.");
            }
        }
    }

    /**
     * @param array<array-key, mixed> $property
     * @param list<string> $keys
     */
    private static function nonNegativeInts(array $property, array $keys, string $where): void
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $property) && (!is_int($property[$key]) || $property[$key] < 0)) {
                throw new InvalidArgumentException("The {$where} \"{$key}\" must be a non-negative integer.");
            }
        }
    }

    /**
     * @param array<array-key, mixed> $node
     * @param list<string> $allowed
     */
    private static function onlyKeys(array $node, array $allowed, string $where): void
    {
        foreach (array_keys($node) as $key) {
            if (!in_array($key, $allowed, true)) {
                throw new InvalidArgumentException("The {$where} carries \"{$key}\", which an elicitation schema does not allow.");
            }
        }
    }
}
