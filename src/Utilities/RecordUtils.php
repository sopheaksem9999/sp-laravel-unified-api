<?php

declare(strict_types=1);

namespace Sopheak\Core\Utilities;

use stdClass;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PDO;
use Sopheak\Core\Services\RecordConfigService;

class RecordUtils
{
    public static function isTenantIdEnabled(): bool
    {
        return RecordConfigService::enableTenantId();
    }

    public static function normalizeTenantId(mixed $tenantId): mixed
    {
        if (is_string($tenantId)) {
            return trim($tenantId);
        }

        return $tenantId;
    }

    public static function isTenantIdMissing(mixed $tenantId): bool
    {
        $tenantId = self::normalizeTenantId($tenantId);

        return null === $tenantId || '' === $tenantId;
    }

    public static function shouldApplyTenantId(object $tableSchema): bool
    {
        return self::isTenantIdEnabled() && (bool) ($tableSchema->hasTenantId ?? false);
    }

    public static function resolveTenantIdFromRequest(Request $request): mixed
    {
        $tenantId = $request->attributes->get('resolved_tenant_id');
        if (!self::isTenantIdMissing($tenantId)) {
            return self::normalizeTenantId($tenantId);
        }

        $requestContext = $request->attributes->get('record_context');
        if (is_array($requestContext)) {
            $tenantId = $requestContext['tenant_id'] ?? null;
            if (!self::isTenantIdMissing($tenantId)) {
                return self::normalizeTenantId($tenantId);
            }
        }

        $tenantId = $request->header(RecordConfigService::tenantHeader());

        return self::normalizeTenantId($tenantId);
    }

    /**
     * RFC 7386 JSON Merge Patch on decoded JSON (objects as stdClass).
     *
     * An object patch merges into the stored object key by key (recursively),
     * `null` removes a key, and anything else (a scalar or a list) replaces. A
     * stored value that is not an object is replaced by the patch.
     */
    public static function jsonMergePatch(mixed $stored, mixed $patch): mixed
    {
        // `[]` is how a JSON body's `{}` arrives, and also an empty list: over a stored object it
        // means no change; over anything else it is the empty list.
        if ([] === $patch) {
            return $stored instanceof stdClass ? $stored : [];
        }

        if (!$patch instanceof stdClass) {
            return $patch;
        }

        $result = $stored instanceof stdClass ? clone $stored : new stdClass();

        foreach (get_object_vars($patch) as $key => $value) {
            if (null === $value) {
                unset($result->{$key});

                continue;
            }

            $result->{$key} = self::jsonMergePatch($result->{$key} ?? null, $value);
        }

        return $result;
    }

    /**
     * A client value as a JSON tree that keeps objects apart from lists: a JSON
     * string is decoded, and a PHP array is an object when it has string keys, a
     * list otherwise (an empty array stays `[]`, see jsonMergePatch()).
     */
    public static function toJsonTree(mixed $value): mixed
    {
        if (is_string($value)) {
            $decoded = json_decode($value, false);

            return JSON_ERROR_NONE === json_last_error() ? $decoded : $value;
        }

        if ($value instanceof stdClass) {
            return $value;
        }

        if (is_array($value)) {
            if ([] !== $value && !array_is_list($value)) {
                $object = new stdClass();
                foreach ($value as $key => $item) {
                    $object->{$key} = self::toJsonTree($item);
                }

                return $object;
            }

            return array_map(self::toJsonTree(...), $value);
        }

        return $value;
    }

    public static function applyCompositeTypes(array $payload, array $columns): array
    {
        if ($columns === []) {
            return $payload;
        }

        $driver = DB::getDriverName();
        if ($driver !== 'pgsql') {
            return $payload;
        }

        $pdo = DB::connection()->getPdo();

        foreach ($columns as $column => $meta) {
            if (!array_key_exists($column, $payload)) {
                continue;
            }

            $type = strtolower((string) ($meta['type'] ?? ''));
            $udtName = $meta['udt_name'] ?? null;
            $udtSchema = $meta['udt_schema'] ?? null;
            $overrideType = $meta['compositeType'] ?? ($meta['composite_type'] ?? null);
            $fields = $meta['compositeFields'] ?? ($meta['composite_fields'] ?? []);

            $typeName = null;
            if (is_string($overrideType) && $overrideType !== '') {
                $typeName = $overrideType;
            } elseif ($type === 'user-defined' && $udtName) {
                if (is_string($udtName) && $udtName !== '') {
                    if (is_string($udtSchema) && $udtSchema !== '' && $udtSchema !== 'public') {
                        $typeName = $udtSchema . '.' . $udtName;
                    } else {
                        $typeName = $udtName;
                    }
                }
            }

            if (!is_string($typeName)) {
                continue;
            }

            if ($typeName === '') {
                continue;
            }

            // Skip JSON types as they are not composite types
            if (in_array(strtolower($typeName), ['json', 'jsonb', 'pg_catalog.json', 'pg_catalog.jsonb'], true)) {
                $value = $payload[$column];
                if (is_array($value) || is_object($value)) {
                    $payload[$column] = json_encode($value);
                }

                continue;
            }

            $value = $payload[$column];
            if (is_string($value)) {
                $decoded = json_decode($value, true);
                if (JSON_ERROR_NONE === json_last_error() && is_array($decoded)) {
                    $value = $decoded;
                }
            }

            if (is_object($value)) {
                $value = get_object_vars($value);
            }

            if (!is_array($value)) {
                continue;
            }

            if (!preg_match('/^[A-Za-z0-9_\.\"]+$/', $typeName)) {
                continue;
            }

            $orderedValues = self::orderCompositeValues($value, is_array($fields) ? $fields : []);
            $payload[$column] = DB::raw(self::buildCompositeSql($typeName, $orderedValues, $pdo));
        }

        return $payload;
    }

    private static function orderCompositeValues(array $value, array $fields): array
    {
        if ($fields !== []) {
            $ordered = [];
            foreach ($fields as $field) {
                $ordered[] = $value[$field] ?? null;
            }

            return $ordered;
        }

        return array_values($value);
    }

    /**
     * @param mixed[] $values
     */
    private static function buildCompositeSql(string $typeName, array $values, PDO $pdo): string
    {
        $parts = array_map(static function (mixed $value) use ($pdo): string {
            if ($value === null) {
                return 'NULL';
            }

            if (is_bool($value)) {
                return $value ? 'TRUE' : 'FALSE';
            }

            if (is_int($value) || is_float($value)) {
                return (string) $value;
            }

            return $pdo->quote((string) $value);
        }, $values);

        return 'ROW(' . implode(',', $parts) . ')::' . $typeName;
    }
}
