<?php

declare(strict_types=1);

namespace Sopheak\Core\Utilities;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Sopheak\Core\Services\RecordConfigService;

/**
 * Finds the tenant-scoped tables and tells which of them PostgreSQL row-level
 * security already covers. Shared by `sp-laravel-api:enable-pgsql-rls` (which
 * creates the policies) and `sp-laravel-api:validate` (which reports gaps), so
 * both read one list of tenant tables.
 */
class TenantRlsInspector
{
    /** The policy name `sp-laravel-api:enable-pgsql-rls` creates. */
    public const POLICY_NAME = 'tenant_isolation';

    public function isPostgres(): bool
    {
        return 'pgsql' === DB::getDriverName();
    }

    /**
     * Tenant tables from the record config: `hasTenantId` is on and the table
     * has the tenant column. A table that is configured but lacks the column is
     * returned in `skipped`, not `tables`.
     *
     * @param array<int, string> $only Limit to these table names when not empty.
     *
     * @return array{tables: list<string>, skipped: list<string>}
     */
    public function resolve(array $only = []): array
    {
        $tenantColumn = RecordConfigService::tenantColumn();
        $tables = [];
        $skipped = [];

        foreach (RecordConfigService::getTableConfig() as $table => $config) {
            if (!is_object($config)) {
                continue;
            }

            if (!(bool) ($config->hasTenantId ?? false)) {
                continue;
            }

            if ([] !== $only && !in_array($table, $only, true)) {
                continue;
            }

            if (!Schema::hasColumn($table, $tenantColumn)) {
                $skipped[] = $table;

                continue;
            }

            $tables[] = $table;
        }

        sort($tables);
        sort($skipped);

        return ['tables' => $tables, 'skipped' => $skipped];
    }

    /**
     * The given tables that have RLS switched on and the `tenant_isolation`
     * policy. A table with only one of the two is not covered. PostgreSQL only.
     *
     * @param array<int, string> $tables
     *
     * @return list<string>
     */
    public function coveredTables(array $tables): array
    {
        if ([] === $tables) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($tables), '?'));

        $rows = DB::select(
            'SELECT c.relname AS name FROM pg_class c'
            . ' JOIN pg_namespace n ON n.oid = c.relnamespace'
            . " WHERE n.nspname = current_schema() AND c.relkind = 'r' AND c.relrowsecurity = true"
            . ' AND c.relname IN (' . $placeholders . ')'
            . ' AND EXISTS (SELECT 1 FROM pg_policies p'
            . '   WHERE p.schemaname = n.nspname AND p.tablename = c.relname AND p.policyname = ?)',
            [...array_values($tables), self::POLICY_NAME],
        );

        $covered = array_map(static fn(object $row): string => (string) $row->name, $rows);
        sort($covered);

        return $covered;
    }

    /**
     * @param array<int, string> $tenantTables
     * @param array<int, string> $covered
     *
     * @return list<string>
     */
    public static function uncovered(array $tenantTables, array $covered): array
    {
        $missing = array_values(array_diff($tenantTables, $covered));
        sort($missing);

        return $missing;
    }
}
