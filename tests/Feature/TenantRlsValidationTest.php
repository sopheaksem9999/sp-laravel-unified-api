<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Feature;

use RuntimeException;
use Illuminate\Support\Facades\Artisan;
use Sopheak\Core\Tests\TestCase;
use Sopheak\Core\Utilities\TenantRlsInspector;

/**
 * `sp-laravel-api:validate` already exits non-zero in this scratch install
 * (no record directories, no rate limiters), so these tests pin the output
 * the RLS check adds, not the exit code.
 */
class TenantRlsValidationTest extends TestCase
{
    public function test_partial_coverage_is_reported_as_an_error(): void
    {
        $this->useInspector(postgres: true, tenantTables: ['rls_alpha', 'rls_beta', 'rls_gamma'], covered: ['rls_alpha', 'rls_beta']);

        $this->artisan('sp-laravel-api:validate')
            // One expectation consumes one output line, so name the table and the fix together.
            ->expectsOutputToContain("'rls_gamma' has no active row-level security (the tenant_isolation policy is missing or RLS is switched off). Run: php artisan sp-laravel-api:enable-pgsql-rls")
            ->doesntExpectOutputToContain("'rls_alpha' has no")
            ->doesntExpectOutputToContain("'rls_beta' has no")
            ->assertExitCode(1);
    }

    public function test_half_configured_table_counts_as_uncovered(): void
    {
        // The inspector reports covered only when RLS is on AND the policy exists,
        // so a table with one of the two simply does not appear in `covered`.
        $this->useInspector(postgres: true, tenantTables: ['rls_full', 'rls_half'], covered: ['rls_full']);

        $this->artisan('sp-laravel-api:validate')
            ->expectsOutputToContain('rls_half')
            ->assertExitCode(1);
    }

    public function test_no_coverage_is_informational_only(): void
    {
        $this->useInspector(postgres: true, tenantTables: ['rls_alpha', 'rls_beta'], covered: []);

        $this->artisan('sp-laravel-api:validate')
            ->expectsOutputToContain('RLS is not enabled on any tenant table')
            ->doesntExpectOutputToContain('enable-pgsql-rls')
            ->run();

        $this->countOutputExpectations();
    }

    public function test_each_uncovered_table_adds_exactly_one_error_to_the_summary(): void
    {
        // validate already reports errors in this scratch install, so compare the
        // summary against a run with the check switched off. This pins the result
        // type: a warning or a missing result would not move the error count.
        $this->useInspector(postgres: false, tenantTables: [], covered: []);
        $baseline = $this->errorCount();
        // The command object is reused within one app and keeps its results.
        $this->refreshApplication();

        $this->useInspector(postgres: true, tenantTables: ['rls_alpha', 'rls_beta', 'rls_gamma'], covered: ['rls_alpha']);

        $this->assertSame($baseline + 2, $this->errorCount());
    }

    public function test_no_coverage_adds_no_error_to_the_summary(): void
    {
        $this->useInspector(postgres: false, tenantTables: [], covered: []);
        $baseline = $this->errorCount();
        // The command object is reused within one app and keeps its results.
        $this->refreshApplication();

        $this->useInspector(postgres: true, tenantTables: ['rls_alpha', 'rls_beta'], covered: []);

        $this->assertSame($baseline, $this->errorCount());
    }

    public function test_full_coverage_adds_no_error_to_the_summary(): void
    {
        $this->useInspector(postgres: false, tenantTables: [], covered: []);
        $baseline = $this->errorCount();
        // The command object is reused within one app and keeps its results.
        $this->refreshApplication();

        $this->useInspector(postgres: true, tenantTables: ['rls_alpha', 'rls_beta'], covered: ['rls_alpha', 'rls_beta']);

        $this->assertSame($baseline, $this->errorCount());
    }

    public function test_an_unreachable_database_does_not_crash_validate(): void
    {
        $this->app->instance(TenantRlsInspector::class, new class () extends TenantRlsInspector {
            public function isPostgres(): bool
            {
                return true;
            }

            public function resolve(array $only = []): array
            {
                throw new RuntimeException('connection refused');
            }
        });

        $this->artisan('sp-laravel-api:validate')
            ->expectsOutputToContain('Could not check row-level security: connection refused')
            ->run();

        $this->countOutputExpectations();
    }

    public function test_check_is_skipped_off_postgres(): void
    {
        $this->useInspector(postgres: false, tenantTables: ['rls_alpha'], covered: []);

        $this->artisan('sp-laravel-api:validate')
            ->doesntExpectOutputToContain('RLS')
            ->run();

        $this->countOutputExpectations();
    }

    /** The "Errors: N" count from the summary `validate` prints. */
    private function errorCount(): int
    {
        Artisan::call('sp-laravel-api:validate');
        preg_match('/Errors:\s+(\d+)/', Artisan::output(), $matches);

        $this->assertArrayHasKey(1, $matches, 'validate printed no error count');

        return (int) $matches[1];
    }

    /**
     * @param list<string> $tenantTables
     * @param list<string> $covered
     */
    private function useInspector(bool $postgres, array $tenantTables, array $covered): void
    {
        $this->app->instance(TenantRlsInspector::class, new class ($postgres, $tenantTables, $covered) extends TenantRlsInspector {
            /**
             * @param list<string> $tenantTables
             * @param list<string> $covered
             */
            public function __construct(private readonly bool $postgres, private readonly array $tenantTables, private readonly array $covered)
            {
            }

            public function isPostgres(): bool
            {
                return $this->postgres;
            }

            /**
             * @return array<string, list<string>>
             */
            public function resolve(array $only = []): array
            {
                return ['tables' => $this->tenantTables, 'skipped' => []];
            }

            public function coveredTables(array $tables): array
            {
                return array_values(array_intersect($tables, $this->covered));
            }
        });
    }
}
