<?php

declare(strict_types=1);

namespace Sopheak\Core\Utilities;

use stdClass;
use Illuminate\Validation\ValidationException;

/**
 * JSON and JSONB columns take the document as an array or as a JSON-encoded string.
 * Web clients and older SDKs send strings; both forms are stored as the same JSON text.
 *
 * - {@see self::decodeForValidation()} turns a string that is a JSON object or list into an
 *   array, so the default `array` rule of a JSON column accepts it.
 * - {@see self::normalize()} turns the value into JSON text for the write: an array is
 *   encoded (the query builder cannot bind one), a string is checked and re-encoded, and a
 *   string that is not a JSON object or list is a 422 that names the column.
 *
 * `record.json_columns.accept_strings` (default true) switches the string form off; arrays are
 * encoded either way.
 */
final class JsonColumnPayload
{
    private const ENCODE_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

    public static function acceptsStrings(): bool
    {
        return (bool) config('record.json_columns.accept_strings', true);
    }

    /**
     * Decode JSON text to arrays, except that an empty object stays an object (`stdClass`).
     * `json_decode($json, true)` turns both `{}` and `[]` into `[]`, so a client could no longer
     * tell an empty settings object from an empty list. Returns null for invalid JSON, like json_decode().
     */
    public static function decodeKeepingEmptyObjects(string $json): mixed
    {
        $decoded = json_decode($json, false);

        return JSON_ERROR_NONE === json_last_error() ? self::objectsToArrays($decoded) : null;
    }

    private static function objectsToArrays(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            if ([] === (array) $value) {
                return $value;
            }

            $array = [];
            foreach ((array) $value as $key => $item) {
                $array[$key] = self::objectsToArrays($item);
            }

            return $array;
        }

        return is_array($value) ? array_map(self::objectsToArrays(...), $value) : $value;
    }

    /**
     * The JSON columns of a table (by declared type).
     *
     * @return list<string>
     */
    public static function columns(object $tableSchema): array
    {
        $columns = [];

        foreach ((array) ($tableSchema->columns ?? []) as $name => $info) {
            if (is_string($name) && is_array($info) && self::isJsonType($info)) {
                $columns[] = $name;
            }
        }

        return $columns;
    }

    /**
     * The data a validator sees: a JSON-encoded object or list in a JSON column is decoded to an array.
     * Anything else is left as it is, so the `array` rule answers a string that is not a document.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function decodeForValidation(object $tableSchema, array $data): array
    {
        if (!self::acceptsStrings()) {
            return $data;
        }

        foreach (self::columns($tableSchema) as $column) {
            if (isset($data[$column]) && is_string($data[$column])) {
                $decoded = json_decode($data[$column], true);

                if (JSON_ERROR_NONE === json_last_error() && is_array($decoded)) {
                    $data[$column] = $decoded;
                }
            }
        }

        return $data;
    }

    /**
     * The payload with every JSON column as JSON text.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     * @throws ValidationException for a string that is not a JSON object or list
     */
    public static function normalize(object $tableSchema, array $payload): array
    {
        foreach (self::columns($tableSchema) as $column) {
            if (!array_key_exists($column, $payload)) {
                continue;
            }

            $value = $payload[$column];

            if (is_array($value) || $value instanceof stdClass) {
                $payload[$column] = json_encode($value, self::ENCODE_FLAGS);

                continue;
            }

            if (is_string($value) && self::acceptsStrings()) {
                // Decoded to objects, so `{}` stays an object and `[]` a list.
                $decoded = json_decode($value, false);

                if (JSON_ERROR_NONE !== json_last_error() || !is_array($decoded) && !$decoded instanceof stdClass) {
                    throw ValidationException::withMessages([
                        $column => [sprintf('The %s field must be an array or a JSON-encoded object or list.', $column)],
                    ]);
                }

                $payload[$column] = json_encode($decoded, self::ENCODE_FLAGS);
            }
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $info a column definition
     */
    private static function isJsonType(array $info): bool
    {
        $type = strtolower((string) ($info['type'] ?? ''));
        $udt = strtolower((string) ($info['udt_name'] ?? ''));

        return str_contains($type, 'json') || in_array($udt, ['json', 'jsonb'], true);
    }
}
