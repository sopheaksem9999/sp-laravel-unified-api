<?php

declare(strict_types=1);

namespace Sopheak\Core\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Sopheak\Core\Services\RecordConfigService;
use Sopheak\Core\Utilities\SchemaRegistryUtils;

class GenerateRecordTablesFromDatabaseCommand extends Command
{
    protected $signature = 'sp-api:generate-all-configs';

    /**
     * The deprecated old-prefix names stay registered as aliases (SPAPI-145). Declared here, not as
     * `name|alias` in the signature: Laravel up to at least 12.74 (Symfony Console 7.2) would register the whole
     * string as one unusable command name.
     *
     * @var list<string>
     */
    protected $aliases = ['sp-laravel-api:generate-all-configs', 'sp-laravel-api:generate-record-tables-from-db', 'sp-api:generate-record-tables-from-db', 'sp-api:generate-tables'];


    protected $description = 'Create RecordTableType config files for all database tables.';

    public function handle(): int
    {
        $this->info('Scanning database tables to generate RecordTableType configs.');

        $existingTables = array_keys(RecordConfigService::getTableConfig());

        $directory = config_path(RecordConfigService::tableConfigPath());
        $this->ensureDirectory($directory);

        $tenantColumn = RecordConfigService::tenantColumn();

        $allTables = $this->getDatabaseTables();
        if ($allTables === []) {
            $this->warn('No tables found in the database.');

            return self::SUCCESS;
        }

        $created = 0;
        $createdTables = [];

        $ignoredTables = [
            // Internal Package Tables
            'sp_attachments',
            'sp_attachment_links',
            'sp_attachment_folders',
            'sp_webhook_endpoints',
            'sp_webhook_subscriptions',
            'sp_webhook_deliveries',
            'sp_roles',
            'sp_permissions',
            'sp_model_has_roles',
            'sp_model_has_permissions',
            'sp_audit_logs',
            'audit_logs',

            // Standard Laravel Tables
            'migrations',
            'failed_jobs',
            'jobs',
            'job_batches',
            'password_resets',
            'password_reset_tokens',
            'personal_access_tokens',
            'sessions',
            'cache',
            'cache_locks',

            // Laravel Passport / OAuth
            'oauth_auth_codes',
            'oauth_access_tokens',
            'oauth_clients',
            'oauth_personal_access_clients',
            'oauth_refresh_tokens',
        ];

        foreach ($allTables as $tableName) {
            if (str_contains((string) $tableName, '_has')) {
                continue;
            }

            if (in_array($tableName, $ignoredTables, true)) {
                continue;
            }

            $configKey = $tableName;

            if (in_array($configKey, $existingTables, true)) {
                continue;
            }

            $filePath = $directory . DIRECTORY_SEPARATOR . $configKey . '.php';

            if (is_file($filePath)) {
                $this->line('Skipping existing config file: ' . $this->relativePath($filePath));

                continue;
            }

            $columns = SchemaRegistryUtils::getTableColumns($tableName);

            $hasTenant = isset($columns[$tenantColumn]);
            $softDeletes = isset($columns['deleted_at']);

            $relationships = $this->detectBelongsToRelationships($columns, $allTables);

            $pmsName = Str::singular($configKey);

            $contents = $this->buildConfigFileContents(
                name: $configKey,
                table: $tableName,
                pmsName: $pmsName,
                hasTenant: $hasTenant,
                softDeletes: $softDeletes,
                relationships: $relationships,
            );

            $this->writeFile($filePath, $contents);

            $this->info('Created RecordTableType config: ' . $this->relativePath($filePath));
            $created++;
            $createdTables[] = $configKey;
        }

        $this->newLine();
        $this->info('Total new record table config files created: ' . $created);

        if ($created > 0) {
            $this->newLine();
            $this->info('Running sp-api:sync-record-columns for the generated configs...');
            // Only the files created above: existing configs are never regenerated here.
            foreach ($createdTables as $createdTable) {
                $this->call('sp-api:sync-record-columns', ['--table' => $createdTable]);
            }
        }

        return self::SUCCESS;
    }

    /**
     * @return string[]
     */
    private function getDatabaseTables(): array
    {
        $driver = DB::getDriverName();

        if ($driver === 'sqlite') {
            $rows = DB::select("SELECT name AS table_name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'");

            return array_map(static fn ($row): string => (string) $row->table_name, $rows);
        }

        if ($driver === 'pgsql') {
            $rows = DB::select("SELECT tablename AS table_name FROM pg_catalog.pg_tables WHERE schemaname NOT IN ('pg_catalog', 'information_schema')");

            return array_map(static fn ($row): string => (string) $row->table_name, $rows);
        }

        $rows = DB::select('SHOW TABLES');
        $tables = [];

        foreach ($rows as $row) {
            $values = array_values((array) $row);
            if (isset($values[0])) {
                $tables[] = (string) $values[0];
            }
        }

        return $tables;
    }

    private function detectBelongsToRelationships(array $columns, array $allTables): array
    {
        $relationships = [];

        foreach (array_keys($columns) as $columnName) {
            if (!str_ends_with((string) $columnName, '_id')) {
                continue;
            }

            if ($columnName === 'id') {
                continue;
            }

            $base = substr((string) $columnName, 0, -3);
            if ($base === '') {
                continue;
            }

            $candidates = [
                $base,
                Str::plural($base),
                Str::snake($base),
                Str::plural(Str::snake($base)),
            ];

            $targetTable = null;

            foreach ($candidates as $candidate) {
                if (in_array($candidate, $allTables, true)) {
                    $targetTable = $candidate;

                    break;
                }
            }

            if ($targetTable === null) {
                continue;
            }

            $alias = $base;

            if (isset($relationships[$alias])) {
                continue;
            }

            $relationships[$alias] = [
                'table' => $targetTable,
                'foreignKey' => $columnName,
                'ownerKey' => 'id',
            ];
        }

        return $relationships;
    }

    private function buildConfigFileContents(string $name, string $table, string $pmsName, bool $hasTenant, bool $softDeletes, array $relationships): string
    {
        $pmsLiteral = var_export($pmsName, true);
        $tableLiteral = var_export($table, true);
        $hasTenantLiteral = $hasTenant ? 'true' : 'false';
        $softDeletesLiteral = $softDeletes ? 'true' : 'false';

        $relationshipsCode = $this->buildRelationshipsCode($relationships);

        return <<<PHP
            <?php

            use Sopheak\\Core\\Types\\RecordBelongsToType;
            use Sopheak\\Core\\Types\\RecordTableType;

            return new RecordTableType(
                table: {$tableLiteral},
                pmsName: {$pmsLiteral},
                hasTenantId: {$hasTenantLiteral},
                softDeletes: {$softDeletesLiteral},
                isAuthRead: true,
                isAuthWrite: true,
                relationships: {$relationshipsCode},
                functions: [],
                triggers: [], // e.g. [MyTriggerClass::class]
            );
            PHP;
    }

    private function buildRelationshipsCode(array $relationships): string
    {
        if ($relationships === []) {
            return '[]';
        }

        $lines = ['['];

        foreach ($relationships as $alias => $rel) {
            $aliasLiteral = var_export($alias, true);
            $tableLiteral = var_export($rel['table'], true);
            $foreignKeyLiteral = var_export($rel['foreignKey'], true);
            $ownerKeyLiteral = var_export($rel['ownerKey'], true);

            $lines[] = '        ' . $aliasLiteral . ' => new RecordBelongsToType(';
            $lines[] = '            table: ' . $tableLiteral . ',';
            $lines[] = '            foreignKey: ' . $foreignKeyLiteral . ',';
            $lines[] = '            ownerKey: ' . $ownerKeyLiteral . ',';
            $lines[] = '        ),';
        }

        $lines[] = '    ]';

        return implode("\n", $lines);
    }

    private function ensureDirectory(string $path): void
    {
        if (is_dir($path)) {
            return;
        }

        if (file_exists($path) && !is_dir($path)) {
            throw new RuntimeException('Path exists and is not a directory: ' . $path);
        }

        if (!mkdir($path, 0o755, true) && !is_dir($path)) {
            throw new RuntimeException('Failed to create directory: ' . $path);
        }
    }

    private function writeFile(string $path, string $contents): void
    {
        $dir = dirname($path);
        if (!is_dir($dir) && (!mkdir($dir, 0o755, true) && !is_dir($dir))) {
            throw new RuntimeException('Failed to create directory: ' . $dir);
        }

        if (file_put_contents($path, $contents) === false) {
            throw new RuntimeException('Failed to write file: ' . $path);
        }
    }

    private function relativePath(string $path): string
    {
        $base = base_path();
        if (str_starts_with($path, $base . DIRECTORY_SEPARATOR)) {
            return substr($path, strlen($base . DIRECTORY_SEPARATOR));
        }

        return $path;
    }
}
