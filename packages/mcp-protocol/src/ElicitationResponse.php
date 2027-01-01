<?php

declare(strict_types=1);

namespace Kinetis\McpProtocol;

use Kinetis\McpProtocol\Exception\JsonRpcException;
use stdClass;

/**
 * A client's `ElicitResult` for one form-mode {@see ElicitationRequest},
 * checked against the schema that request carried before anything reads
 * it.
 *
 * Only an accepted response carries content. Its members must be the
 * schema's own properties, every required one present, and each value of
 * the property's type: a string (within `minLength`/`maxLength`, counted
 * in characters, and one of its enum values when it has any), a number
 * (an integer for an `integer` property, within `minimum`/`maximum`), a
 * boolean, or a list of the multi-select enum's strings (within
 * `minItems`/`maxItems`). A string's `format` is a rendering hint for the
 * client and is not checked. A declined or cancelled response has no
 * content, and any it carries is ignored.
 */
final readonly class ElicitationResponse
{
    /**
     * @param array<string, string|int|float|bool|list<string>> $content
     */
    private function __construct(
        public ElicitationAction $action,
        public array $content,
    ) {}

    public function accepted(): bool
    {
        return $this->action === ElicitationAction::Accept;
    }

    /**
     * $value is the `inputResponses` member named $key.
     *
     * @throws JsonRpcException -32602 when $value is not an elicitation
     *     result $request admits
     */
    public static function fromWire(mixed $value, ElicitationRequest $request, string $key): self
    {
        $value = JsonRpcCodec::toObjectTree($value);
        $where = "The inputResponses \"{$key}\" member";

        if (!$value instanceof stdClass) {
            throw JsonRpcException::invalidParams("{$where} must be an elicitation result object.");
        }

        $action = is_string($value->action ?? null) ? ElicitationAction::tryFrom($value->action) : null;

        if ($action === null) {
            throw JsonRpcException::invalidParams("{$where} must carry an \"action\" of accept, decline or cancel.");
        }

        if ($action !== ElicitationAction::Accept) {
            return new self($action, []);
        }

        $content = $value->content ?? new stdClass();

        if (!$content instanceof stdClass) {
            throw JsonRpcException::invalidParams("{$where} \"content\" must be an object.");
        }

        $properties = $request->properties();
        $accepted = [];

        foreach (get_object_vars($content) as $name => $item) {
            if (!array_key_exists($name, $properties)) {
                throw JsonRpcException::invalidParams("{$where} answers \"{$name}\", which the request did not ask for.");
            }

            $accepted[$name] = self::value($item, $properties[$name], "{$where} \"{$name}\"");
        }

        foreach ($request->required() as $name) {
            if (!array_key_exists($name, $accepted)) {
                throw JsonRpcException::invalidParams("{$where} is missing the required \"{$name}\".");
            }
        }

        return new self($action, $accepted);
    }

    /**
     * @param array<string, mixed> $schema
     * @return string|int|float|bool|list<string>
     */
    private static function value(mixed $value, array $schema, string $where): string|int|float|bool|array
    {
        return match ($schema['type'] ?? null) {
            'string' => self::string($value, $schema, $where),
            'number', 'integer' => self::number($value, $schema, $where),
            'boolean' => is_bool($value) ? $value : throw JsonRpcException::invalidParams("{$where} must be a boolean."),
            default => self::selection($value, $schema, $where),
        };
    }

    /**
     * @param array<string, mixed> $schema
     */
    private static function string(mixed $value, array $schema, string $where): string
    {
        if (!is_string($value)) {
            throw JsonRpcException::invalidParams("{$where} must be a string.");
        }

        $choices = self::choices($schema);

        if ($choices !== null && !in_array($value, $choices, true)) {
            throw JsonRpcException::invalidParams("{$where} must be one of the offered values.");
        }

        // Characters, as JSON Schema counts them; PCRE rather than
        // mbstring, so the package keeps requiring nothing but PHP.
        $length = preg_match_all('/./su', $value);

        if ($length === false) {
            throw JsonRpcException::invalidParams("{$where} must be valid UTF-8.");
        }

        if ((isset($schema['minLength']) && $length < $schema['minLength']) || (isset($schema['maxLength']) && $length > $schema['maxLength'])) {
            throw JsonRpcException::invalidParams("{$where} has a length outside the requested bounds.");
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $schema
     */
    private static function number(mixed $value, array $schema, string $where): int|float
    {
        if (!is_int($value) && !is_float($value)) {
            throw JsonRpcException::invalidParams("{$where} must be a number.");
        }

        if (($schema['type'] ?? null) === 'integer') {
            // JSON has one number type: `5.0` is an integer value too.
            if (is_float($value) && (!is_finite($value) || $value !== floor($value))) {
                throw JsonRpcException::invalidParams("{$where} must be an integer.");
            }

            $value = (int) $value;
        }

        if ((isset($schema['minimum']) && $value < $schema['minimum']) || (isset($schema['maximum']) && $value > $schema['maximum'])) {
            throw JsonRpcException::invalidParams("{$where} is outside the requested range.");
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $schema
     * @return list<string>
     */
    private static function selection(mixed $value, array $schema, string $where): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw JsonRpcException::invalidParams("{$where} must be a list of strings.");
        }

        /** @var array<string, mixed> $items ElicitationRequest admits an array schema only with its items */
        $items = $schema['items'] ?? [];
        $choices = self::choices($items) ?? [];

        foreach ($value as $item) {
            if (!is_string($item) || !in_array($item, $choices, true)) {
                throw JsonRpcException::invalidParams("{$where} must list only the offered values.");
            }
        }

        $count = count($value);

        if ((isset($schema['minItems']) && $count < $schema['minItems']) || (isset($schema['maxItems']) && $count > $schema['maxItems'])) {
            throw JsonRpcException::invalidParams("{$where} selects a number of values outside the requested bounds.");
        }

        /** @var list<string> $value */
        return $value;
    }

    /**
     * The values an enum offers, from `enum`, `oneOf` or `anyOf`, or null
     * when the schema is not an enum.
     *
     * @param array<string, mixed> $schema
     * @return list<string>|null
     */
    private static function choices(array $schema): ?array
    {
        if (isset($schema['enum'])) {
            /** @var list<string> */
            return $schema['enum'];
        }

        foreach (['oneOf', 'anyOf'] as $keyword) {
            if (isset($schema[$keyword])) {
                /** @var list<array{const: string, title: string}> $options */
                $options = $schema[$keyword];

                return array_column($options, 'const');
            }
        }

        return null;
    }
}
