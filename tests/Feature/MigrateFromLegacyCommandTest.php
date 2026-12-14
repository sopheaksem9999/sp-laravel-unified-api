<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Feature;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Sopheak\Core\Tests\TestCase;

/** SPAPI-151: sp-api:migrate-from-legacy is registered, gated by its config flag and idempotent. */
class MigrateFromLegacyCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('permissions', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
        });
        Schema::create('roles', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
        });
        Schema::create('role_has_permissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('role_id');
        });
        Schema::create('model_has_roles', function (Blueprint $table): void {
            $table->unsignedBigInteger('role_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
        });
        Schema::create('model_has_permissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('permission_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
        });

        DB::table('permissions')->insert([['id' => 1, 'name' => 'view:invoice', 'guard_name' => 'web'], ['id' => 2, 'name' => 'delete:invoice', 'guard_name' => 'web']]);
        DB::table('roles')->insert([['id' => 1, 'name' => 'Accountant', 'guard_name' => 'web']]);
        DB::table('role_has_permissions')->insert([['permission_id' => 1, 'role_id' => 1], ['permission_id' => 2, 'role_id' => 1]]);
        DB::table('model_has_roles')->insert([['role_id' => 1, 'model_type' => 'App\\User', 'model_id' => 7]]);
        DB::table('model_has_permissions')->insert([['permission_id' => 1, 'model_type' => 'App\\User', 'model_id' => 8]]);
    }

    public function test_the_command_and_its_alias_are_registered(): void
    {
        $all = $this->app->make(Kernel::class)->all();

        $this->assertArrayHasKey('sp-api:migrate-from-legacy', $all);
        $this->assertArrayHasKey('sp-laravel-api:migrate-from-legacy', $all);
    }

    public function test_it_copies_legacy_rows_to_the_sp_tables_and_is_idempotent(): void
    {
        Config::set('permissions.migrate_from_legacy', true);

        foreach ([1, 2] as $run) {
            $this->artisan('sp-api:migrate-from-legacy')->expectsOutputToContain('Migration complete!')->assertExitCode(0);

            $this->assertSame(['delete:invoice', 'view:invoice'], DB::table('sp_permissions')->orderBy('name')->pluck('name')->all(), 'run ' . $run);
            $this->assertSame(['invoice', 'invoice'], DB::table('sp_permissions')->pluck('group')->all());
            $this->assertSame(['Accountant'], DB::table('sp_roles')->pluck('name')->all());
            $this->assertSame(2, DB::table('sp_role_permissions')->count());
            $this->assertSame(1, DB::table('sp_model_has_roles')->count());
            $this->assertSame(1, DB::table('sp_model_permissions')->count());
        }

        $this->assertSame(2, DB::table('permissions')->count(), 'legacy tables are never modified');
    }

    public function test_without_the_flag_it_asks_first_and_stops_on_no(): void
    {
        Config::set('permissions.migrate_from_legacy', false);

        $this->artisan('sp-api:migrate-from-legacy')
            ->expectsConfirmation('Do you want to proceed anyway?', 'no')
            ->assertExitCode(1);

        $this->assertSame(0, DB::table('sp_permissions')->count());
    }

    public function test_force_skips_the_flag_check(): void
    {
        Config::set('permissions.migrate_from_legacy', false);

        $this->artisan('sp-api:migrate-from-legacy', ['--force' => true])->assertExitCode(0);

        $this->assertSame(2, DB::table('sp_permissions')->count());
    }

    public function test_without_legacy_tables_it_has_nothing_to_do(): void
    {
        foreach (['permissions', 'roles', 'role_has_permissions', 'model_has_roles', 'model_has_permissions'] as $table) {
            Schema::drop($table);
        }

        $this->artisan('sp-api:migrate-from-legacy', ['--force' => true])
            ->expectsOutputToContain('No legacy permission tables found')
            ->assertExitCode(0);
    }
}
