<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Unit;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Schema;
use Sopheak\Core\Services\RecordConfigService;
use Sopheak\Core\Tests\TestCase;
use Sopheak\Core\Utilities\SchemaRegistryUtils;

/**
 * SPAPI-150: one ignore list for generate-all-configs and sync-record-columns, and a PostgreSQL table scan
 * limited to the connection's schema.
 */
class IgnoredTablesTest extends TestCase
{
    public function test_every_table_created_by_a_package_migration_is_ignored(): void
    {
        $created = [];
        foreach (glob(dirname(__DIR__, 2) . '/database/migrations/*.php') ?: [] as $file) {
            $source = (string) file_get_contents($file);
            preg_match_all("/Schema::create\(\s*'([^']+)'/", $source, $matches);
            array_push($created, ...$matches[1]);
            preg_match_all("/Schema::rename\(\s*'([^']+)'\s*,\s*'([^']+)'/", $source, $renames);
            array_push($created, ...$renames[1], ...$renames[2]);
        }

        $this->assertNotEmpty($created);

        foreach (array_unique($created) as $table) {
            $this->assertTrue(SchemaRegistryUtils::isIgnoredTable($table), $table . ' is created by this package and must be ignored');
        }
    }

    public function test_the_list_covers_the_names_the_old_lists_missed(): void
    {
        foreach (['sp_role_permissions', 'sp_model_permissions', 'sp_document_folders', 'sp_attachment_links', 'sp_attachment_folders', 'queue_jobs', 'queue_failed_jobs', 'sp_model_has_roles', 'migrations'] as $table) {
            $this->assertContains($table, SchemaRegistryUtils::ignoredTables());
        }
    }

    public function test_pivot_rule_matches_has_between_underscores_only(): void
    {
        $this->assertTrue(SchemaRegistryUtils::isIgnoredTable('model_has_roles'));
        $this->assertTrue(SchemaRegistryUtils::isIgnoredTable('sqlite_sequence'));
        $this->assertFalse(SchemaRegistryUtils::isIgnoredTable('hashtags'));
        $this->assertFalse(SchemaRegistryUtils::isIgnoredTable('has_children'));
        $this->assertFalse(SchemaRegistryUtils::isIgnoredTable('wishlist_hash'));
        $this->assertFalse(SchemaRegistryUtils::isIgnoredTable('customers'));
    }

    public function test_the_postgresql_table_query_is_scoped_to_the_current_schema(): void
    {
        $sql = SchemaRegistryUtils::databaseTablesSql('pgsql');

        $this->assertStringContainsString('current_schema()', $sql);
        $this->assertStringNotContainsString('NOT IN', $sql);
        $this->assertStringNotContainsString("'public'", $sql);
    }

    public function test_generate_all_configs_creates_no_config_for_any_package_table(): void
    {
        Config::set('record.table_config_path', 'records/tables-ignore-test');
        $dir = config_path(RecordConfigService::tableConfigPath());
        @mkdir($dir, 0o755, true);

        foreach (['sp_role_permissions', 'sp_model_permissions', 'sp_document_folders', 'sp_attachment_links', 'queue_jobs', 'queue_failed_jobs', 'role_has_things'] as $name) {
            Schema::create($name, function (Blueprint $table): void {
                $table->id();
            });
        }

        Schema::create('real_things', function (Blueprint $table): void {
            $table->id();
        });
        SchemaRegistryUtils::refresh();

        $this->artisan('sp-api:generate-all-configs')->assertExitCode(0);

        $files = array_map(basename(...), glob($dir . '/*.php') ?: []);
        array_map(unlink(...), glob($dir . '/*.php') ?: []);
        @rmdir($dir);

        $this->assertSame(['real_things.php'], array_values($files));
    }
}
