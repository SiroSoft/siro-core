<?php

declare(strict_types=1);

namespace Siro\Core;

trait ModelSerialization
{
    /** @var array<int, string> */
    protected array $appends = [];

    /**
     * Convert model to array (excluding hidden fields, including appends).
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $array = [];

        foreach ($this->attributes as $key => $value) {
            if (!in_array($key, $this->hidden, true)) {
                $array[$key] = $this->getAttribute($key);
            }
        }

        // Append virtual attributes
        foreach ($this->appends as $attribute) {
            if (!in_array($attribute, $this->hidden, true)) {
                $array[$attribute] = $this->getAttribute($attribute);
            }
        }

        return $array;
    }

    /**
     * Serialize the model to JSON (implements JsonSerializable).
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): mixed
    {
        return $this->toArray();
    }

    /**
     * Magic getter for attributes.
     */
    public function __get(string $name): mixed
    {
        return $this->getAttribute($name);
    }

    /**
     * Magic setter for attributes.
     */
    public function __set(string $name, mixed $value): void
    {
        $this->setAttribute($name, $value);
    }

    /**
     * Check if an attribute exists.
     */
    public function __isset(string $name): bool
    {
        return array_key_exists($name, $this->attributes);
    }

    /**
     * Get the hidden attributes.
     *
     * @return array<int, string>
     */
    public function getHidden(): array
    {
        return $this->hidden;
    }

    /**
     * Set the hidden attributes.
     *
     * @param array<int, string> $hidden
     */
    public function setHidden(array $hidden): self
    {
        $this->hidden = $hidden;
        return $this;
    }

    /**
     * Set the attribute casts.
     *
     * @param array<string, string> $casts
     */
    public function setCasts(array $casts): self
    {
        $this->casts = $casts;
        return $this;
    }

    /**
     * Get the appended attributes.
     *
     * @return array<int, string>
     */
    public function getAppends(): array
    {
        return $this->appends;
    }

    /**
     * Set the appended attributes.
     *
     * @param array<int, string> $appends
     */
    public function setAppends(array $appends): self
    {
        $this->appends = $appends;
        return $this;
    }

    /**
     * Cast an attribute to a native PHP type.
     */
    private function castAttribute(string $key, mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        $castType = $this->casts[$key] ?? '';

        return match ($castType) {
            'int', 'integer' => is_numeric($value) ? (int) $value : 0,
            'float', 'double', 'real' => is_numeric($value) ? (float) $value : 0.0,
            'string' => match (true) {
                is_bool($value) => $value ? '1' : '',
                is_scalar($value) => (string) $value,
                default => '',
            },
            'bool', 'boolean' => (bool) $value,
            'array' => is_array($value) ? $value : (is_string($value) ? json_decode($value, true) ?? [] : []),
            'object' => is_object($value) ? $value : (is_string($value) ? json_decode($value) : null),
            'json' => is_array($value) ? $value : (is_string($value) ? $this->decodeJsonCast($value) : $value),
            'datetime', 'date' => $value instanceof \DateTimeInterface
                ? $value->format('Y-m-d H:i:s')
                : (is_string($value) ? new \DateTime($value) : $value),
            default => $value,
        };
    }

    /**
     * Decode a stored `'json'` cast value.
     *
     * Valid JSON decodes to its native value (including `null` for the
     * literal `'null'` and scalars for `'"x"'`/`'123'`/`'true'`). A string
     * that is not valid JSON is returned untouched — it must never be
     * silently swallowed into `[]` (legacy rows may hold plain text).
     */
    private function decodeJsonCast(string $value): mixed
    {
        $decoded = json_decode($value, true);
        return json_last_error() === JSON_ERROR_NONE ? $decoded : $value;
    }

    /**
     * Check whether a string is valid JSON (decode error state only).
     */
    private function isJsonString(string $value): bool
    {
        json_decode($value);
        return json_last_error() === JSON_ERROR_NONE;
    }

    /**
     * Normalize dirty attributes for the database driver.
     *
     * PHP `false` binds as `''` under PDO MySQL, which fails strict mode
     * (1366) on boolean/tinyint columns — so `bool` casts become 0/1 here
     * instead of forcing every app to normalize by hand.
     *
     * `json` casts are encoded the same way: an array/object value becomes
     * a JSON string before binding; a string that is already valid JSON is
     * left untouched, a string that is not valid JSON is encoded as a JSON
     * scalar (so it round-trips back to the same string on read);
     * `null` stays `null`.
     *
     * `array` and `object` casts follow the exact same rules (M14): without
     * this an array bound verbatim, PDO stringified it to the literal
     * `"Array"` (data destroyed, no error), and an object fatalled on the
     * string conversion. The read side (`castAttribute`) already decodes a
     * JSON string for both casts, so encoding here makes them round-trip.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function castForDatabase(array $data): array
    {
        foreach ($data as $key => $value) {
            $cast = $this->casts[$key] ?? '';
            if ($cast === 'bool' || $cast === 'boolean') {
                if ($value !== null) {
                    $data[$key] = !empty($value) ? 1 : 0;
                }
            }
            if ($cast === 'json' || $cast === 'array' || $cast === 'object') {
                if (is_string($value)) {
                    if (!$this->isJsonString($value)) {
                        $encoded = json_encode($value);
                        if ($encoded !== false) {
                            $data[$key] = $encoded;
                        }
                    }
                } elseif (is_array($value) || is_object($value)) {
                    $encoded = json_encode($value);
                    $data[$key] = $encoded === false ? ($cast === 'object' ? '{}' : '[]') : $encoded;
                }
            }
        }
        return $data;
    }
}
