<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Sopheak\Core\Tests\TestCase;

/** SPAPI-153: sp-api:clean-webhook-deliveries, modelled on clean-audit-logs and sp-api-go `clean.go`. */
class CleanWebhookDeliveriesCommandTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('sp_webhook_deliveries');
        Schema::create('sp_webhook_deliveries', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('event');
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
        });

        Config::set('webhooks.enabled', true);
        Config::set('webhooks.retention_days', 30);

        foreach ([['old1', 40], ['old2', 31], ['old3', 90], ['new1', 5], ['new2', 29]] as [$id, $age]) {
            DB::table('sp_webhook_deliveries')->insert(['id' => $id, 'event' => 'x', 'created_at' => Carbon::now()->subDays($age), 'updated_at' => Carbon::now()]);
        }
    }

    /** @return list<string> */
    private function ids(): array
    {
        return DB::table('sp_webhook_deliveries')->orderBy('id')->pluck('id')->all();
    }

    public function test_it_deletes_deliveries_older_than_the_configured_retention_in_batches(): void
    {
        $this->artisan('sp-api:clean-webhook-deliveries', ['--force' => true, '--batch-size' => 2])
            ->expectsOutputToContain('Successfully deleted 3 webhook deliveries.')
            ->assertExitCode(0);

        $this->assertSame(['new1', 'new2'], $this->ids());
    }

    public function test_the_old_prefix_alias_works(): void
    {
        $this->artisan('sp-laravel-api:clean-webhook-deliveries', ['--force' => true])->assertExitCode(0);

        $this->assertSame(['new1', 'new2'], $this->ids());
    }

    public function test_dry_run_deletes_nothing(): void
    {
        $this->artisan('sp-api:clean-webhook-deliveries', ['--dry-run' => true])
            ->expectsOutputToContain('DRY RUN: Would delete 3 webhook deliveries.')
            ->assertExitCode(0);

        $this->assertCount(5, $this->ids());
    }

    public function test_days_overrides_the_config(): void
    {
        Config::set('webhooks.retention_days');

        $this->artisan('sp-api:clean-webhook-deliveries', ['--force' => true, '--days' => 60])->assertExitCode(0);

        $this->assertSame(['new1', 'new2', 'old1', 'old2'], $this->ids());
    }

    public function test_it_refuses_when_the_webhooks_module_is_off(): void
    {
        Config::set('webhooks.enabled', false);

        $this->artisan('sp-api:clean-webhook-deliveries', ['--force' => true])
            ->expectsOutputToContain('The webhooks module is disabled')
            ->assertExitCode(1);

        $this->assertCount(5, $this->ids());
    }

    public function test_a_missing_or_zero_retention_is_an_error_unless_days_is_given(): void
    {
        foreach ([null, 0] as $value) {
            Config::set('webhooks.retention_days', $value);

            $this->artisan('sp-api:clean-webhook-deliveries', ['--force' => true])
                ->expectsOutputToContain('No retention period configured')
                ->assertExitCode(1);
        }

        $this->assertCount(5, $this->ids());
    }

    public function test_bad_options_are_errors(): void
    {
        $this->artisan('sp-api:clean-webhook-deliveries', ['--force' => true, '--days' => 'abc'])->assertExitCode(1);
        $this->artisan('sp-api:clean-webhook-deliveries', ['--force' => true, '--days' => -3])->assertExitCode(1);
        $this->artisan('sp-api:clean-webhook-deliveries', ['--force' => true, '--batch-size' => 0])->assertExitCode(1);

        $this->assertCount(5, $this->ids());
    }

    public function test_a_non_interactive_run_needs_force_or_dry_run(): void
    {
        $this->artisan('sp-api:clean-webhook-deliveries', ['--no-interaction' => true])
            ->expectsOutputToContain('Pass --force')
            ->assertExitCode(1);

        $this->assertCount(5, $this->ids());
    }

    public function test_an_interactive_no_cancels(): void
    {
        $this->artisan('sp-api:clean-webhook-deliveries')
            ->expectsConfirmation('Are you sure you want to delete 3 webhook deliveries?', 'no')
            ->expectsOutputToContain('Operation cancelled.')
            ->assertExitCode(0);

        $this->assertCount(5, $this->ids());
    }

    public function test_nothing_to_delete_is_a_success(): void
    {
        $this->artisan('sp-api:clean-webhook-deliveries', ['--force' => true, '--days' => 365])
            ->expectsOutputToContain('No webhook deliveries found older than 365 days.')
            ->assertExitCode(0);
    }
}
