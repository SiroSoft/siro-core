<?php

declare(strict_types=1);

namespace Siro\Core\Ai;

/**
 * Structured output: decode LLM JSON and validate it against a small
 * JSON-schema subset (G9 A2).
 *
 * Supported schema keys: `type` (object/string/integer/number/boolean/
 * array), `required`, `properties`, `enum`, `items`,
 * `additionalProperties`. Any violation throws
 * an AiException with a clear, path-qualified message — broken JSON is
 * never returned. Error messages never embed more than 200 characters
 * of an offending value (long values are truncated).
 *
 * Note on Validator.php: its rule language is flat (`'field' =>
 * 'required|integer'`) and cannot express nested `properties` / `items`
 * / `enum` with path-qualified messages, so the subset is validated
 * recursively here instead of through Validator::make().
 *
 * @package Siro\Core\Ai
 */
final class StructuredOutput
{
    /**
     * Decode a JSON string then validate it against the schema.
     *
     * @param array<string, mixed> $schema
     * @return array<mixed, mixed>
     *
     * @throws AiException on invalid JSON, a non-object/array payload, or a schema violation.
     */
    public static function decode(string $json, array $schema): array
    {
        $decoded = json_decode($json, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new AiException('Structured output is not valid JSON: ' . json_last_error_msg() . '.');
        }
        if (!is_array($decoded)) {
            throw new AiException(
                'Structured output must decode to a JSON object or array, got ' . gettype($decoded) . '.'
            );
        }
        return self::validate($decoded, $schema);
    }

    /**
     * Validate decoded data against the schema subset.
     *
     * @param array<mixed, mixed> $data
     * @param array<string, mixed> $schema
     * @return array<mixed, mixed> the data unchanged
     *
     * @throws AiException on any schema violation.
     */
    public static function validate(array $data, array $schema): array
    {
        self::checkValue($data, $schema, '$');
        return $data;
    }

    /**
     * Normalise a nested schema value to a string-keyed array.
     *
     * @return array<string, mixed>
     */
    private static function asSchema(mixed $schema, string $path): array
    {
        if (!is_array($schema)) {
            throw new AiException("Structured output schema error at '{$path}': schema must be an array.");
        }
        $out = [];
        foreach ($schema as $key => $value) {
            if (is_string($key)) {
                $out[$key] = $value;
            }
        }
        return $out;
    }

    /**
     * @param mixed $value
     * @param array<string, mixed> $schema
     */
    private static function checkValue(mixed $value, array $schema, string $path): void
    {
        $type = $schema['type'] ?? null;
        if ($type !== null) {
            if (!is_string($type)) {
                throw new AiException("Structured output schema error at '{$path}': 'type' must be a string.");
            }
            self::checkType($value, $type, $path);
        }

        if (isset($schema['enum'])) {
            $enum = $schema['enum'];
            if (!is_array($enum)) {
                throw new AiException("Structured output schema error at '{$path}': 'enum' must be an array.");
            }
            if (!in_array($value, array_values($enum), true)) {
                $allowed = self::describeValues(array_values($enum));
                throw new AiException(
                    "Structured output validation failed at '{$path}': value must be one of [{$allowed}], got "
                    . self::describeValue($value) . '.'
                );
            }
        }

        // `required` is enforced for any object-shaped value, whether
        // or not the schema gates on `type: object`: a required-only
        // schema (no `type`, no `properties`) must still reject a
        // payload that omits a required field.
        if ($type === 'object' || ($type === null && (isset($schema['properties']) || isset($schema['required'])))) {
            if (!is_array($value)) {
                // A schema with `properties`/`required` describes an
                // object: a non-array value must fail, never silently pass.
                throw new AiException(
                    "Structured output validation failed at '{$path}': expected object, got "
                    . self::describeValue($value) . '.'
                );
            }
            $required = $schema['required'] ?? [];
            if (is_array($required)) {
                foreach ($required as $field) {
                    if (!is_string($field)) {
                        continue;
                    }
                    if (!array_key_exists($field, $value)) {
                        throw new AiException(
                            "Structured output validation failed at '{$path}': missing required field '{$field}'."
                        );
                    }
                }
            }
            $properties = $schema['properties'] ?? [];
            if (is_array($properties)) {
                foreach ($properties as $field => $fieldSchema) {
                    if (!is_string($field) || !is_array($fieldSchema)) {
                        continue;
                    }
                    if (array_key_exists($field, $value)) {
                        $childPath = $path === '$' ? $field : $path . '.' . $field;
                        self::checkValue($value[$field], self::asSchema($fieldSchema, $field), $childPath);
                    }
                }
            }
            // additionalProperties:false rejects any key the schema
            // does not declare (JSON Schema semantics: with no
            // `properties` at all, every key is additional).
            if (($schema['additionalProperties'] ?? null) === false) {
                $declared = is_array($properties) ? array_keys($properties) : [];
                foreach (array_keys($value) as $field) {
                    if (!in_array($field, $declared, true)) {
                        throw new AiException(
                            "Structured output validation failed at '{$path}': additional property '{$field}' "
                            . 'is not allowed (additionalProperties is false).'
                        );
                    }
                }
            }
        }

        if ($type === 'array' && isset($schema['items']) && is_array($schema['items']) && is_array($value)) {
            $itemsSchema = self::asSchema($schema['items'], $path);
            foreach ($value as $index => $item) {
                self::checkValue($item, $itemsSchema, $path . '[' . $index . ']');
            }
        }
    }

    private static function checkType(mixed $value, string $type, string $path): void
    {
        $valid = match ($type) {
            // An empty array is ambiguous in PHP (json_decode('{}') and
            // json_decode('[]') both yield []); accept it as an object.
            'object' => is_array($value) && (!array_is_list($value) || $value === []),
            'array' => is_array($value),
            'string' => is_string($value),
            'integer' => is_int($value),
            'number' => is_int($value) || is_float($value),
            'boolean' => is_bool($value),
            default => null,
        };
        if ($valid === null) {
            throw new AiException(
                "Structured output schema error at '{$path}': unsupported type '{$type}' "
                . '(supported: object, string, integer, number, boolean, array).'
            );
        }
        if ($valid === false) {
            throw new AiException(
                "Structured output validation failed at '{$path}': expected {$type}, got "
                . self::describeValue($value) . '.'
            );
        }
    }

    /**
     * Short human-readable description of a value for error messages.
     * String values are capped at 200 characters so a huge offending
     * value can never bloat an exception (previously a 5 KB value was
     * embedded verbatim).
     */
    private static function describeValue(mixed $value): string
    {
        if (is_string($value)) {
            return 'string "' . self::truncate($value) . '"';
        }
        if (is_int($value) || is_float($value)) {
            return gettype($value) . ' ' . (string) $value;
        }
        if (is_bool($value)) {
            return $value ? 'boolean true' : 'boolean false';
        }
        if ($value === null) {
            return 'null';
        }
        if (is_array($value)) {
            return array_is_list($value) ? 'array' : 'object';
        }
        return gettype($value);
    }

    /** @param list<mixed> $values */
    private static function describeValues(array $values): string
    {
        $parts = [];
        foreach ($values as $value) {
            $parts[] = is_string($value) ? '"' . self::truncate($value) . '"' : self::describeValue($value);
        }
        return implode(', ', $parts);
    }

    /** Cap an embedded string at 200 characters (multibyte-safe). */
    private static function truncate(string $value): string
    {
        if (mb_strlen($value) <= 200) {
            return $value;
        }
        return mb_substr($value, 0, 200) . '… [truncated]';
    }
}
