<?php

declare(strict_types=1);

namespace Sopheak\Core\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Sopheak\Core\Services\RecordConfigService;
use Sopheak\Core\Utilities\TenantRlsInspector;

class EnablePgsqlRlsCommand extends Command
{
    protected $signature = 'sp-api:enable-pgsql-rls
                            {--connection= : PGSQL connection name}
                            {--dry-run : Print SQL instead of executing}
                            {--table=* : Specific tables only (repeatable)}';

    /**
     * The deprecated old-prefix names stay registered as aliases (SPAPI-145). Declared here, not as
     * `name|alias` in the signature: Laravel up to at least 12.74 (Symfony Console 7.2) would register the whole
     * string as one unusable command name.
     *
     * @var list<string>
     */
    protected $aliases = ['sp-laravel-api:enable-pgsql-rls'];

    protected $description = 'Enable PostgreSQL Row-Level Security on tenant-scoped tables';

    public function handle(): int
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->error('This command only supports PostgreSQL.');

            return Command::FAILURE;
        }

        $tenantColumn = RecordConfigService::tenantColumn();
        $columnType = RecordConfigService::tenantColumnType();
        $castType = $this->resolveCastType($columnType);

        $tables = $this->resolveTables();

        if (empty($tables)) {
            $this->warn('No tenant-scoped tables found matching the criteria.');

            return Command::SUCCESS;
        }

        $this->line(sprintf('Found %d table(s) with tenant column <comment>%s</comment>.', count($tables), $tenantColumn));

        $dryRun = (bool) $this->option('dry-run');
        $connection = $this->option('connection');

        foreach ($tables as $table) {
            $statements = $this->buildStatements($table, $tenantColumn, $castType);

            foreach ($statements as $sql) {
                if ($dryRun) {
                    $this->line($sql);
                } else {
                    DB::connection($connection)->statement($sql);
                    $this->info(sprintf('Applied RLS on <comment>%s</comment>.', $table));
                }
            }
        }

        if ($dryRun) {
            $this->info('Dry-run complete. No changes were made.');
        } else {
            $this->info('RLS enabled successfully on all tenant-scoped tables.');
        }

        return Command::SUCCESS;
    }

    protected function resolveTables(): array
    {
        $tenantColumn = RecordConfigService::tenantColumn();
        $resolved = app(TenantRlsInspector::class)->resolve((array) $this->option('table'));

        foreach ($resolved['skipped'] as $table) {
            $this->warn(sprintf('Skipping <comment>%s</comment>: column <comment>%s</comment> does not exist.', $table, $tenantColumn));
        }

        return $resolved['tables'];
    }

    /**
     * @return array<int, string>
     */
    protected function buildStatements(string $table, string $tenantColumn, string $castType): array
    {
        return [
            sprintf('ALTER TABLE %s ENABLE ROW LEVEL SECURITY;', $table),
            // CREATE POLICY has no IF NOT EXISTS: drop first so the command can be re-run
            // on a table that already has the policy (for example with RLS switched off).
            sprintf('DROP POLICY IF EXISTS tenant_isolation ON %s;', $table),
            // current_setting(.., true) is NULL only until the setting is first set on a connection; after
            // any SET, set_config or RESET it reads back as ''. NULLIF treats both as "no tenant" and the
            // cast only ever sees a real value (casting '' to bigint or uuid raises 22P02).
            sprintf(
                "CREATE POLICY tenant_isolation ON %s"
                . " USING (NULLIF(current_setting('app.tenant_id', true), '') IS NULL"
                . " OR %s = NULLIF(current_setting('app.tenant_id', true), '')::%s);",
                $table,
                $tenantColumn,
                $castType
            ),
        ];
    }

    protected function resolveCastType(string $columnType): string
    {
        return match ($columnType) {
            'integer', 'bigint' => 'bigint',
            'uuid' => 'uuid',
            default => 'text',
        };
    }
}
